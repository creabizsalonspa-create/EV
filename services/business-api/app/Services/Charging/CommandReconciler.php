<?php

namespace App\Services\Charging;

use App\Models\ChargerCommand;
use App\Models\Charging\SessionLink;
use App\Models\ChargingSession;
use App\Models\Reservation;
use App\Models\Station;
use Illuminate\Support\Facades\DB;

/** Observe already authenticated, applied source evidence. Never send commands. */
class CommandReconciler
{
    public function forSession(int $sessionId): int
    {
        $link = SessionLink::where('charging_session_id', $sessionId)->first();
        if (! $link) {
            return 0;
        }
        $count = 0;
        foreach (['start' => $link->start_command_id, 'stop' => $link->stop_command_id] as $action => $id) {
            if ($id !== null) {
                $count += (int) $this->forCommand($id, $sessionId, $action);
            }
        }

        return $count;
    }

    public function forCommand(int $id, ?int $expectedSessionId = null, ?string $expectedAction = null): bool
    {
        // Only the command is locked. Do not invert cancellation's command -> link
        // order or hold source/session locks while waiting for an outbox claim.
        return DB::transaction(function () use ($id, $expectedSessionId, $expectedAction) {
            $command = ChargerCommand::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($command->status === 'cancelled'
                || ($expectedAction !== null && $command->action !== $expectedAction)) {
                return false;
            }
            $payload = $command->payload;
            if (! isset($payload['session_id'])
                || ($expectedSessionId !== null && $payload['session_id'] !== $expectedSessionId)) {
                return false;
            }
            $link = SessionLink::where('charging_session_id', $command->payload['session_id'])->first();
            if (! $link || $link->closed_without_dispatch_at !== null || $link->transaction_id === null || $link->started_at === null || ! in_array($command->action, ['start', 'stop'], true) || ($command->action === 'start' ? $link->start_command_id : $link->stop_command_id) !== $command->id) {
                return false;
            }
            $binding = DB::table('csms_bindings')->where('id', $link->binding_id)->first();
            if (! $binding || $binding->station_id !== $command->station_id || $binding->identifier !== $link->identifier || $binding->protocol !== $link->protocol) {
                return false;
            }
            $session = ChargingSession::findOrFail($link->charging_session_id);
            $reservation = Reservation::find($session->reservation_id);
            $station = Station::find($binding->station_id);
            if (! $reservation || ! $station || $station->source !== 'simulator'
                || $session->roaming_order_id !== null || $reservation->station_id !== $station->id
                || $reservation->connector_mapping_id !== $link->connector_mapping_id
                || $reservation->charging_evse_id !== $session->charging_evse_id) {
                return false;
            }
            $end = $command->action === 'stop';
            if ($end && ! OcppTransactionId::matchesStop(
                $link->protocol, $command->payload['transaction_id'] ?? null, $link->transaction_id
            )) {
                return false;
            }
            if ($end && ($link->ended_at === null || $session->status !== 'stopped' || $session->stopped_at === null)) {
                return false;
            }
            $event = DB::table('csms_inbox_events')->where('link_id', $link->id)->where('outcome', 'applied')->where('type', $end ? 'ended' : 'started')->orderBy('id')->first();
            if (! $event || ! AppliedCommandReceipt::matches($event, $link, $session, $end)) {
                return false;
            }
            if (DB::table('command_source_observations')->where('command_id', $command->id)->exists()) {
                return false;
            }
            DB::table('command_source_observations')->insert(['command_id' => $command->id, 'inbox_event_id' => $event->id, 'prior_status' => $command->status, 'prior_failure_code' => $command->failure_code, 'observed_state' => $end ? 'ended' : 'started', 'command_acceptance_verified' => false, 'created_at' => now()]);
            $command->update(['status' => 'source_observed', 'failure_code' => null]);

            return true;
        }, 3);
    }
}
