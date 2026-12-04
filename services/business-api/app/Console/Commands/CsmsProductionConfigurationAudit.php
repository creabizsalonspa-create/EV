<?php

namespace App\Console\Commands;

use App\Services\Charging\ChargerCertificateVerifier;
use App\Services\Charging\CsmsEndpoint;
use App\Services\Charging\CsmsGraphqlTransport;
use App\Services\Charging\DirectSourceAuthority;
use App\Services\Charging\OperationsTrustPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class CsmsProductionConfigurationAudit extends Command
{
    protected $signature = 'csms:production-config-audit';

    protected $description = 'Read-only production charging configuration audit; never authorizes deployment or hardware';

    private function https(mixed $value): bool
    {
        return (CsmsEndpoint::parse($value)['scheme'] ?? null) === 'https';
    }

    private function graphqlEndpoint(mixed $value): bool
    {
        return $this->https($value) && app(CsmsGraphqlTransport::class)->approved($value);
    }

    private function independentSecrets(): bool
    {
        $secrets = [config('csms.graphql_secret'), config('csms.event_secret'), config('csms.ingress_secret'), config('csms.operations_oauth_client_secret')];
        foreach ($secrets as $secret) {
            if (! is_string($secret) || strlen($secret) < 32 || strlen($secret) > 4096 || preg_match('/[\x00-\x20\x7f]/', $secret)) {
                return false;
            }
        }

        return count(array_unique($secrets, SORT_STRING)) === count($secrets);
    }

    private function pinnedKeys(): bool
    {
        return OperationsTrustPolicy::keys(config('csms.operations_oauth_public_keys'));
    }

    private function pinsConfigured(): bool
    {
        $pins = config('csms.certificate_issuer_pins');
        if (! is_array($pins) || ! array_is_list($pins) || count($pins) < 1 || count($pins) > 64) {
            return false;
        }
        foreach ($pins as $pin) {
            if (! is_string($pin) || ! preg_match('/^[a-f0-9]{64}$/D', $pin)) {
                return false;
            }
        }

        // ChargerCertificateVerifier compares lowercase fingerprints exactly
        // and excludes locally denied issuers. A configured but completely
        // denied trust set cannot pass even this configuration-only audit.
        $denied = config('csms.certificate_denied_issuers', []);
        if (! is_array($denied) || ! array_is_list($denied)) {
            return false;
        }
        foreach ($denied as $pin) {
            if (! is_string($pin) || ! preg_match('/^[a-f0-9]{64}$/D', $pin)) {
                return false;
            }
        }

        return count(array_unique($pins)) === count($pins)
            && array_diff($pins, $denied) !== [];
    }

    private function schemaConfigured(): bool
    {
        try {
            foreach (['csms_bindings', 'charger_source_registrations', 'charger_certificates', 'csms_session_links', 'csms_inbox_events', 'charging_status_observations', 'charger_commands'] as $table) {
                if (! Schema::hasTable($table)) {
                    return false;
                }
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function certificateAuthority(): array
    {
        $currentRoots = [];
        if ($this->pinsConfigured()) {
            try {
                $currentRoots = app(ChargerCertificateVerifier::class)->issuers();
            } catch (Throwable) {
                // Report unusable local trust without exposing paths or PEMs.
            }
        }
        $threshold = now()->addDays(7)->timestamp;
        $expiring = array_filter($currentRoots, fn (array $root) => $root['parsed']['validTo_time_t'] <= $threshold);

        return ['current_roots' => count($currentRoots), 'roots_expiring_within_seven_days' => count($expiring)];
    }

    /** Evaluate only configured adapters; disabled features are not proven ready. */
    private function adapterConfiguration(): array
    {
        $source = $this->graphqlEndpoint(config('csms.graphql_url'));
        $registration = config('csms.upstream_registration_enabled') === true;
        $monitoring = config('csms.registered_live_monitoring_enabled') === true;
        $diagnostics = config('csms.production_diagnostics_enabled') === true;
        $sourceAuthorityCurrent = false;
        if (($monitoring || $diagnostics) && $source) {
            try {
                app(DirectSourceAuthority::class)->requireCurrent();
                $sourceAuthorityCurrent = true;
            } catch (Throwable) {
                // Missing or stale local authority is a blocked capability,
                // not permission to provision an epoch from the audit.
            }
        }
        $origin = CsmsEndpoint::parse(config('csms.production_diagnostic_upload_origin'));
        $diagnosticOrigin = ($origin['scheme'] ?? null) === 'https'
            && in_array($origin['path'] ?? '', ['', '/'], true);
        $enabled = [
            'upstream_registration' => $registration,
            'registered_live_monitoring' => $monitoring,
            'registered_diagnostics' => $diagnostics,
        ];
        $configured = [
            'upstream_registration' => $source,
            'registered_live_monitoring' => $source && $sourceAuthorityCurrent,
            'registered_diagnostics' => $source && $sourceAuthorityCurrent && $diagnosticOrigin
                && config('csms.diagnostic_logs_enabled') === true
                && config('csms.operations_auth_mode') === 'oauth2',
        ];
        $report = [];
        foreach ($enabled as $name => $active) {
            $report[$name] = ! $active ? 'disabled' : ($configured[$name]
                ? 'configuration_only_live_validation_required' : 'configuration_blocked');
        }
        // The existing simulator-only command adapters must not become
        // production-ready simply because the global configuration passes.
        foreach (['remote_session_control', 'firmware_dispatch', 'safe_reset', 'continuous_fault_worker'] as $name) {
            $report[$name] = 'production_adapter_not_verified';
        }

        return $report;
    }

    public function handle(): int
    {
        $certificateAuthority = $this->certificateAuthority();
        $adapters = $this->adapterConfiguration();
        $base = config('csms.operations_base_url');
        $client = config('csms.operations_oauth_client_id');
        $scope = config('csms.operations_oauth_scope');
        $checks = [
            'production_environment' => app()->environment('production'),
            'simulator_and_local_http_disabled' => ! config('csms.simulator_enabled')
                && ! config('csms.session_bridge_enabled') && ! config('csms.ingress_allow_local_http')
                && ! config('csms.upstream_registration_allow_local_http'),
            'source_https' => $this->graphqlEndpoint(config('csms.graphql_url')),
            'operations_https_and_audience' => $this->https($base)
                && $base === rtrim($base, '/') && $base === config('csms.operations_oauth_audience'),
            'oauth_https_and_identity' => config('csms.operations_auth_mode') === 'oauth2'
                && $this->https(config('csms.operations_oauth_token_url')) && $this->https(config('csms.operations_oauth_issuer'))
                && is_string($client) && preg_match('/^[A-Za-z0-9._-]{1,200}$/D', $client) === 1
                && is_string($scope) && preg_match('/^[A-Za-z0-9:._-]{1,100}$/D', $scope) === 1,
            'independent_service_secrets' => $this->independentSecrets(),
            'pinned_rsa_public_keys' => $this->pinnedKeys(),
            'certificate_issuer_pins_configured' => $this->pinsConfigured(),
            'certificate_issuer_bundle_usable' => $certificateAuthority['current_roots'] > 0,
            'canonical_tables_present' => $this->schemaConfigured(),
            'enabled_adapter_configuration_consistent' => ! in_array('configuration_blocked', $adapters, true),
        ];
        $complete = ! in_array(false, $checks, true);
        $this->line(json_encode([
            'status' => $complete ? 'configuration_checks_passed_live_validation_required' : 'blocked',
            'configuration_checks_passed' => $complete,
            'checks' => $checks,
            'certificate_authority' => $certificateAuthority,
            'adapter_configuration' => $adapters,
            'source_connected' => false,
            'oauth_token_verified' => false,
            'certificate_chain_verified' => false,
            'production_transport_verified' => false,
            'device_commands_sent' => false,
            'database_mutations' => false,
            'production_ready' => false,
            'physical_hardware_accepted' => false,
        ], JSON_THROW_ON_ERROR));

        return $complete ? self::SUCCESS : self::FAILURE;
    }
}
