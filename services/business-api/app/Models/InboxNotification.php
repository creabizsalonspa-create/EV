<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class InboxNotification extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['metadata' => 'array'];

    protected $attributes = ['read_at' => null];

    /**
     * Both opening and closure escalation notices contain cross-company
     * operator identifiers; access
     * depends on the recipient's CURRENT role, not just who received them.
     * This single scope also constrains counters and read/unread mutations.
     */
    public function scopeVisibleTo(Builder $query, User $actor): Builder
    {
        // Use source-owned, static JSON paths for the two supported database
        // engines. Compare as TEXT, avoiding casts of untrusted JSON numbers
        // that could throw on malformed historical metadata in PostgreSQL.
        $driver = $query->getConnection()->getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
            abort(503, 'Operational inbox database driver is not verified.');
        }
        $field = static function (string $key) use ($driver): string {
            if ($driver === 'pgsql') {
                return "inbox_notifications.metadata->>'{$key}'";
            }

            // SQLite JSON columns are stored as text. A truncated historical
            // payload must fail closed for this row, not break the entire inbox.
            // CASE guards json_extract itself, avoiding "malformed JSON" errors.
            return 'CASE WHEN json_valid(inbox_notifications.metadata) '
                ."THEN CAST(json_extract(inbox_notifications.metadata, '$.{$key}') AS TEXT) "
                .'ELSE NULL END';
        };
        // Bind the full four-field local notice. Unknown metadata must not
        // appear in private inboxes, counters or read-state mutations.
        $incidentShape = $driver === 'pgsql'
            ? "json_typeof(inbox_notifications.metadata::json) = 'object' "
                ."AND json_typeof(inbox_notifications.metadata::json->'condition_key') = 'string' "
                ."AND json_typeof(inbox_notifications.metadata::json->'transition_revision') = 'number' "
                ."AND json_typeof(inbox_notifications.metadata::json->'consent_epoch') = 'string' "
                ."AND json_typeof(inbox_notifications.metadata::json->'source') = 'string' "
                .'AND (SELECT COUNT(*) = 4 AND COUNT(DISTINCT key) = 4 FROM json_each('
                ."CASE WHEN json_typeof(inbox_notifications.metadata::json) = 'object' "
                ."THEN inbox_notifications.metadata::json ELSE '{}'::json END))"
            : 'CASE WHEN json_valid(inbox_notifications.metadata) THEN '
                ."json_type(inbox_notifications.metadata) = 'object' "
                ."AND json_type(inbox_notifications.metadata, '$.condition_key') = 'text' "
                ."AND json_type(inbox_notifications.metadata, '$.transition_revision') = 'integer' "
                ."AND json_type(inbox_notifications.metadata, '$.consent_epoch') = 'text' "
                ."AND json_type(inbox_notifications.metadata, '$.source') = 'text' "
                .'AND (SELECT COUNT(*) = 4 AND COUNT(DISTINCT key) = 4 FROM json_each(inbox_notifications.metadata)) '
                .'ELSE 0 END';
        $station = $field('station_id');
        $company = $field('company_id');
        $charger = $field('charger_id');
        $command = $field('command_id');
        $caseId = $field('case_id');
        $source = $field('source');
        $boolean = static function (string $key, bool $expected) use ($driver): string {
            $literal = $expected ? 'true' : 'false';
            if ($driver === 'pgsql') {
                return "(jsonb_typeof(inbox_notifications.metadata::jsonb->'{$key}') = 'boolean' "
                    ."AND inbox_notifications.metadata->>'{$key}' = '{$literal}')";
            }

            // SQLite JSON is text; parse only when valid and insist on the
            // original JSON boolean type, not a cast-compatible number.
            return 'CASE WHEN json_valid(inbox_notifications.metadata) THEN '
                ."json_type(inbox_notifications.metadata, '$.{$key}') = '{$literal}' "
                .'ELSE 0 END';
        };
        $caseOpenedWithoutProof = $boolean('source_observed', false);
        $caseObservedWithProof = $boolean('source_observed', true);
        $simulatorKinds = [
            'charging.fault.simulated',
            'charging.fault.recovered.simulated',
            'charging.fault.reminder.simulated',
            'charging.monitor.requires_review.simulated',
            'charging.monitor.resumed.simulated',
        ];
        $caseKinds = [
            'charging.operational_case.opened',
            'charging.operational_case.review_resolved',
            'charging.operational_case.source_observed',
        ];
        $operationalKinds = array_merge($simulatorKinds, $caseKinds);
        $adminSimulatorKinds = [
            'charging.fault.escalated.simulated',
            'charging.fault.escalation_closed.simulated',
        ];
        $provenanceKinds = array_merge($operationalKinds, $adminSimulatorKinds);
        $sourceSimulatorKinds = array_merge($simulatorKinds, $adminSimulatorKinds);
        // Physical verification has NEVER been observed by these source-only
        // workflows. Require a JSON boolean false, not a string/number that
        // happens to compare equal after casting, for structured notices.
        $physicalFalse = $driver === 'pgsql'
            ? "jsonb_typeof(inbox_notifications.metadata::jsonb->'physical_verification') = 'boolean'"
                ." AND inbox_notifications.metadata->>'physical_verification' = 'false'"
            : 'CASE WHEN json_valid(inbox_notifications.metadata) THEN '
                ."json_type(inbox_notifications.metadata) = 'object' "
                ."AND json_type(inbox_notifications.metadata, '$.physical_verification') = 'false' "
                // SQLite json_extract reads the FIRST duplicate key while
                // PHP json_decode uses the LAST: deny an ambiguous payload,
                // including duplicate station, command and physical flags.
                .'AND (SELECT COUNT(*) = COUNT(DISTINCT key) '
                .'FROM json_each(inbox_notifications.metadata)) '
                .'ELSE 0 END';

        // Role and asset ownership are checked INSIDE the statement that
        // reads/updates the inbox. A revoked vendor cannot reuse an already
        // built query to see a transferred company's station/charger IDs.
        $providerInvoice = $field('invoice_id');
        $providerDispute = $field('external_dispute_id');
        $noMoney = $boolean('real_money_moved', false);
        $providerProof = '('.$physicalFalse.') AND ('.$noMoney.') AND ('.$boolean('review_only', true).') AND '.$field('evidence')." = 'STRIPE_TEST_CONTRACT'";

        return $query->where('user_id', $actor->id)
            ->where(function (Builder $visible) use ($providerInvoice, $providerDispute, $providerProof): void {
                $visible->where('kind', '!=', 'payment.provider_dispute.test')
                    ->orWhere(function (Builder $notice) use ($providerInvoice, $providerDispute, $providerProof): void {
                        $notice->whereRaw($providerProof)
                            ->whereExists(function ($current) use ($providerInvoice, $providerDispute): void {
                                $current->selectRaw('1')->from('external_disputes as notice_dispute')
                                    ->join('gateway_checkouts as notice_checkout', 'notice_checkout.id', '=', 'notice_dispute.checkout_id')
                                    ->join('finance_invoices as notice_invoice', 'notice_invoice.id', '=', 'notice_checkout.invoice_id')
                                    ->join('users as notice_recipient', 'notice_recipient.id', '=', 'inbox_notifications.user_id')
                                    ->where('notice_recipient.account_status', 'active')
                                    ->whereRaw("CAST(notice_invoice.id AS TEXT) = {$providerInvoice}")
                                    ->whereRaw("CAST(notice_dispute.id AS TEXT) = {$providerDispute}")
                                    ->where(function ($party): void {
                                        $party->where(fn ($customer) => $customer->where('notice_recipient.role', 'customer')->whereColumn('notice_invoice.user_id', 'notice_recipient.id'))
                                            ->orWhere(fn ($vendor) => $vendor->where('notice_recipient.role', 'vendor')->whereColumn('notice_invoice.vendor_id', 'notice_recipient.id'));
                                    });
                            });
                    });
            })
            ->where(function (Builder $provenance) use ($provenanceKinds, $physicalFalse): void {
                $provenance->whereNotIn('kind', $provenanceKinds)
                    // A metadata-null legacy text notice has no physical
                    // claims or private asset fields to misrepresent.
                    ->orWhereNull('metadata')
                    ->orWhereRaw('('.$physicalFalse.')');
            })
            // A simulator or on-call notification is local source evidence,
            // never provider/live data. Its persisted source cannot be
            // promoted merely by rewriting metadata after delivery.
            ->where(function (Builder $simulated) use ($sourceSimulatorKinds, $source): void {
                $simulated->whereNotIn('kind', $sourceSimulatorKinds)
                    ->orWhereNull('metadata')
                    ->orWhereRaw("{$source} = 'simulator'");
            })
            // An opened case has no source observation; the resolved and
            // source-observed notice types are emitted only after such
            // source evidence exists. Read/unread scopes share this guard.
            ->where(function (Builder $cases) use (
                $caseKinds, $caseOpenedWithoutProof, $caseObservedWithProof
            ): void {
                $cases->whereNotIn('kind', $caseKinds)
                    ->orWhereNull('metadata')
                    ->orWhere(function (Builder $known) use (
                        $caseOpenedWithoutProof, $caseObservedWithProof
                    ): void {
                        $known->where(function (Builder $opened) use ($caseOpenedWithoutProof): void {
                            $opened->where('kind', 'charging.operational_case.opened')
                                ->whereRaw($caseOpenedWithoutProof);
                        })->orWhere(function (Builder $verified) use ($caseObservedWithProof): void {
                            $verified->whereIn('kind', [
                                'charging.operational_case.review_resolved',
                                'charging.operational_case.source_observed',
                            ])->whereRaw($caseObservedWithProof);
                        });
                    });
            })
            ->where(function (Builder $visible) use ($field, $incidentShape): void {
                $visible->where('kind', '!=', 'operations.incident.review')
                    ->orWhereExists(function ($active) use ($field, $incidentShape): void {
                        $active->selectRaw('1')->from('users as alert_admin')
                            ->whereColumn('alert_admin.id', 'inbox_notifications.user_id')
                            ->whereRaw('('.$incidentShape.')')
                            ->where('alert_admin.role', 'admin')
                            ->where('alert_admin.account_status', 'active')
                            ->whereRaw('CAST(alert_admin.auth_epoch AS TEXT) = '.$field('consent_epoch'))
                            ->whereRaw($field('source')." = 'local_operational_observation'")
                            ->whereExists(function ($receipt) use ($field): void {
                                $receipt->selectRaw('1')->from('operational_incident_alert_receipts as alert_receipt')
                                    ->whereColumn('alert_receipt.user_id', 'alert_admin.id')
                                    ->whereColumn('alert_receipt.notification_id', 'inbox_notifications.id')
                                    ->whereRaw('alert_receipt.condition_key = '.$field('condition_key'))
                                    ->whereRaw('CAST(alert_receipt.transition_revision AS TEXT) = '.$field('transition_revision'))
                                    ->whereRaw('CAST(alert_receipt.consent_epoch AS TEXT) = '.$field('consent_epoch'));
                            });
                    });
            })
            ->where(function (Builder $visible) use ($adminSimulatorKinds): void {
                $visible->whereNotIn('kind', $adminSimulatorKinds)
                    ->orWhereExists(function ($active) {
                        $active->selectRaw('1')->from('users as active_admin')
                            ->whereColumn('active_admin.id', 'inbox_notifications.user_id')
                            ->where('active_admin.role', 'admin')
                            ->where('active_admin.account_status', 'active');
                    });
            })
            ->where(function (Builder $visible) use (
                $actor, $simulatorKinds, $caseKinds, $operationalKinds,
                $station, $company, $charger, $command, $caseId
            ): void {
                $visible->whereNotIn('kind', $operationalKinds)
                    // Preserve text-only historical notices that predate
                    // structured metadata; they contain no asset references.
                    ->orWhereNull('metadata')
                    ->orWhere(function (Builder $fault) use (
                        $actor, $simulatorKinds, $station, $company, $charger
                    ): void {
                        $fault->whereIn('kind', $simulatorKinds)
                            ->whereExists(function ($current) use (
                                $actor, $station, $company, $charger
                            ): void {
                                $current->selectRaw('1')
                                    ->from('vendor_companies as visible_company')
                                    ->join('users as visible_vendor', 'visible_vendor.id',
                                        '=', 'visible_company.owner_id')
                                    ->join('vendor_sites as visible_site',
                                        'visible_site.company_id', '=', 'visible_company.id')
                                    ->join('stations as visible_station',
                                        'visible_station.id', '=', 'visible_site.station_id')
                                    ->join('vendor_chargers as visible_charger', function ($join): void {
                                        $join->on('visible_charger.company_id', '=', 'visible_company.id')
                                            ->on('visible_charger.site_id', '=', 'visible_site.id');
                                    })
                                    ->where('visible_company.owner_id', $actor->id)
                                    ->where('visible_vendor.role', 'vendor')
                                    ->where('visible_station.vendor_id', $actor->id)
                                    ->whereRaw("CAST(visible_station.id AS TEXT) = {$station}")
                                    ->whereRaw("CAST(visible_company.id AS TEXT) = {$company}")
                                    ->whereRaw("CAST(visible_charger.id AS TEXT) = {$charger}");
                            });
                    })
                    ->orWhere(function (Builder $case) use (
                        $actor, $caseKinds, $station, $command, $caseId
                    ): void {
                        $case->whereIn('kind', $caseKinds)
                            ->whereExists(function ($current) use (
                                $actor, $station, $command, $caseId
                            ): void {
                                $current->selectRaw('1')
                                    ->from('stations as visible_station')
                                    ->join('users as visible_vendor',
                                        'visible_vendor.id', '=', 'visible_station.vendor_id')
                                    ->join('charger_commands as visible_command',
                                        'visible_command.station_id', '=', 'visible_station.id')
                                    ->join('charging_operational_cases as visible_case',
                                        'visible_case.command_id', '=', 'visible_command.id')
                                    ->where('visible_vendor.role', 'vendor')
                                    ->where('visible_station.vendor_id', $actor->id)
                                    ->whereRaw("CAST(visible_station.id AS TEXT) = {$station}")
                                    ->whereRaw("CAST(visible_command.id AS TEXT) = {$command}")
                                    ->whereRaw("CAST(visible_case.id AS TEXT) = {$caseId}");
                            });
                    });
            });
    }
}
