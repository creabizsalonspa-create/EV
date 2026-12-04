<?php

namespace Tests\Feature;

use App\Models\OcpiProvider;
use App\Models\User;
use App\Services\Ocpi\CredentialExchange;
use App\Services\Ocpi\OcpiException;
use App\Services\Ocpi\PartnerClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OcpiCredentialTraceTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): OcpiProvider
    {
        Http::preventStrayRequests();
        config([
            'ocpi.connections.trace-contract' => [
                'managed_credentials' => true,
                'origin' => 'https://partner.example',
                'versions_path' => '/ocpi/versions',
                'authorization_token' => base64_encode('SYNTHETIC-NON-LIVE-BOOTSTRAP'),
                'party_country' => 'NL',
                'party_id' => 'ABC',
                'party_role' => 'CPO',
            ],
            'ocpi.local_credentials' => [
                'url' => 'https://platform.example/api/roaming-protocol/versions',
                'roles' => [[
                    'role' => 'EMSP',
                    'country_code' => 'AE',
                    'party_id' => 'EVX',
                    'business_details' => ['name' => 'Synthetic partner trace test'],
                ]],
            ],
        ]);

        return OcpiProvider::create([
            'owner_id' => User::factory()->create(['role' => 'vendor'])->id,
            'name' => 'Synthetic peer trace test',
            'connection_key' => 'trace-contract',
            'authorized' => true,
        ]);
    }

    private function reply(string $url): array
    {
        $data = str_ends_with($url, '/ocpi/versions')
            ? [['version' => '2.2.1', 'url' => 'https://partner.example/ocpi/2.2.1']]
            : ['version' => '2.2.1', 'endpoints' => [[
                'identifier' => 'credentials', 'role' => 'RECEIVER',
                'url' => 'https://partner.example/ocpi/2.2.1/credentials',
            ]]];

        return ['status_code' => 1000, 'timestamp' => now()->toISOString(), 'data' => $data];
    }

    public function test_managed_credential_discovery_checks_both_tracing_ids_on_each_page(): void
    {
        $provider = $this->fixture();
        Http::fake(function ($request) {
            return Http::response($this->reply($request->url()), 200, [
                'X-Request-ID' => $request->header('X-Request-ID')[0],
                'X-Correlation-ID' => $request->header('X-Correlation-ID')[0],
            ]);
        });

        $endpoint = app(CredentialExchange::class)->endpoint($provider, base64_encode('SYNTHETIC-NON-LIVE-BOOTSTRAP'));
        $this->assertSame('https://partner.example/ocpi/2.2.1/credentials', $endpoint);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('ocpi_credential_links', 0);
        $this->assertDatabaseCount('ocpi_credential_operations', 0);
    }

    public function test_partial_and_mismatched_credential_echoes_cannot_be_accepted_or_replayed(): void
    {
        $provider = $this->fixture();
        $mode = 'partial';
        Http::fake(function ($request) use (&$mode) {
            $headers = ['X-Request-ID' => $request->header('X-Request-ID')[0]];
            if ($mode === 'mismatch') {
                $headers['X-Correlation-ID'] = 'wrong-peer-correlation';
            }

            return Http::response($this->reply($request->url()), 200, $headers);
        });

        foreach (['partial', 'mismatch'] as $mode) {
            try {
                app(CredentialExchange::class)->endpoint($provider, base64_encode('SYNTHETIC-NON-LIVE-BOOTSTRAP'));
                $this->fail('Unverified credentials discovery was accepted.');
            } catch (OcpiException $error) {
                $this->assertStringContainsString('credentials request failed', $error->getMessage());
            }
        }
        Http::assertSentCount(2);
        $this->assertDatabaseCount('ocpi_credential_links', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
    }

    #[TestWith(['replayed'])]
    #[TestWith(['partial'])]
    #[TestWith(['swapped'])]
    public function test_second_discovery_response_cannot_reuse_or_change_the_first_request_trace(string $mode): void
    {
        $provider = $this->fixture();
        $first = null;
        Http::fake(function ($request) use (&$first, $mode) {
            $headers = [
                'X-Request-ID' => $request->header('X-Request-ID')[0],
                'X-Correlation-ID' => $request->header('X-Correlation-ID')[0],
            ];
            if ($first === null) {
                $first = $headers;
            } elseif ($mode === 'replayed') {
                $headers = $first;
            } elseif ($mode === 'partial') {
                unset($headers['X-Correlation-ID']);
            } else {
                $headers = [
                    'X-Request-ID' => $headers['X-Correlation-ID'],
                    'X-Correlation-ID' => $headers['X-Request-ID'],
                ];
            }

            return Http::response($this->reply($request->url()), 200, $headers);
        });
        try {
            app(CredentialExchange::class)->endpoint($provider, base64_encode('SYNTHETIC-NON-LIVE-BOOTSTRAP'));
            $this->fail('Second-page credentials evidence was accepted with an unrelated trace.');
        } catch (OcpiException $error) {
            $this->assertSame('Partner credentials request failed; private transport details are withheld.', $error->getMessage());
            $this->assertStringNotContainsString('SYNTHETIC', $error->getMessage());
        }
        Http::assertSentCount(2);
        $this->assertDatabaseCount('ocpi_credential_links', 0);
        $this->assertDatabaseCount('ocpi_credential_operations', 0);
        $this->assertDatabaseCount('charger_commands', 0);
        $this->assertDatabaseCount('ocpi_roaming_commands', 0);
    }

    public function test_credentials_discovery_rejects_invalid_peer_envelope_dates_without_followup_requests(): void
    {
        $provider = $this->fixture();
        $time = 'yesterday';
        Http::fake(function ($request) use (&$time) {
            $reply = $this->reply($request->url());
            $reply['timestamp'] = $time;

            return Http::response($reply, 200, [
                'X-Request-ID' => $request->header('X-Request-ID')[0],
                'X-Correlation-ID' => $request->header('X-Correlation-ID')[0],
            ]);
        });
        foreach (['yesterday', '2025-02-30T08:00:00Z', '2025-03-10 08:00:00', '2025-03-10T08:00:00+00:00', '0000-01-01T00:00:00Z'] as $time) {
            try {
                app(CredentialExchange::class)->endpoint($provider, base64_encode('SYNTHETIC-NON-LIVE-BOOTSTRAP'));
                $this->fail('Malformed credentials response timestamp was accepted.');
            } catch (OcpiException $error) {
                $this->assertStringContainsString('credentials request failed', $error->getMessage());
            }
        }
        Http::assertSentCount(5);
        $this->assertDatabaseCount('ocpi_credential_links', 0);
        $this->assertDatabaseCount('ocpi_credential_operations', 0);
    }

    public function test_failed_or_oversized_credential_response_cannot_continue_discovery(): void
    {
        $provider = $this->fixture();
        $status = 503;
        Http::fake(function ($request) use (&$status) {
            return Http::response(str_repeat('S', 65537), $status, [
                'X-Request-ID' => $request->header('X-Request-ID')[0],
                'X-Correlation-ID' => $request->header('X-Correlation-ID')[0],
            ]);
        });
        foreach ([503, 200] as $status) {
            try {
                app(CredentialExchange::class)->endpoint($provider, base64_encode('SYNTHETIC-NON-LIVE-BOOTSTRAP'));
                $this->fail('An unsuccessful or oversized credential response continued discovery.');
            } catch (OcpiException $error) {
                $this->assertSame('Partner credentials request failed; private transport details are withheld.', $error->getMessage());
            }
        }
        Http::assertSentCount(2);
        $this->assertDatabaseCount('ocpi_credential_links', 0);
        $this->assertDatabaseCount('ocpi_credential_operations', 0);
        $this->assertDatabaseCount('finance_invoices', 0);
        $this->assertDatabaseCount('charger_commands', 0);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_credentials_discovery_rejects_continuation_without_following_it(int $page): void
    {
        $provider = $this->fixture();
        $count = 0;
        Http::fake(function ($request) use (&$count, $page) {
            $headers = [
                'X-Request-ID' => $request->header('X-Request-ID')[0],
                'X-Correlation-ID' => $request->header('X-Correlation-ID')[0],
            ];
            if (++$count === $page) {
                $headers['Link'] = '<https://partner.example/ocpi/continuation>; rel="next"';
            }

            return Http::response($this->reply($request->url()), 200, $headers);
        });
        try {
            app(CredentialExchange::class)->endpoint($provider, base64_encode('SYNTHETIC-NON-LIVE-BOOTSTRAP'));
            $this->fail('Incomplete credential discovery was accepted.');
        } catch (OcpiException $error) {
            $this->assertSame('Partner credentials request failed; private transport details are withheld.', $error->getMessage());
        }
        Http::assertSentCount($page);
        $this->assertDatabaseCount('ocpi_credential_links', 0);
        $this->assertDatabaseCount('ocpi_credential_operations', 0);
    }

    public function test_credentials_discovery_accepts_ocpi_implicit_utc_envelope(): void
    {
        $provider = $this->fixture();
        Http::fake(function ($request) {
            $reply = $this->reply($request->url());
            $reply['timestamp'] = '2025-03-10T08:00:00';

            return Http::response($reply, 200, [
                'X-Request-ID' => $request->header('X-Request-ID')[0],
                'X-Correlation-ID' => $request->header('X-Correlation-ID')[0],
            ]);
        });
        $url = app(CredentialExchange::class)->endpoint($provider, base64_encode('SYNTHETIC-NON-LIVE-BOOTSTRAP'));
        $this->assertSame('https://partner.example/ocpi/2.2.1/credentials', $url);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('ocpi_credential_operations', 0);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_catalog_negotiation_rejects_year_zero_without_publishing_endpoints(int $invalidPage): void
    {
        $provider = $this->fixture();
        config([
            'ocpi.connections.trace-contract.managed_credentials' => false,
            'ocpi.contract_review_authorization_required' => false,
        ]);
        $page = 0;
        Http::fake(function ($request) use (&$page, $invalidPage) {
            $reply = $this->reply($request->url());
            if (++$page === $invalidPage) {
                $reply['timestamp'] = '0000-01-01T00:00:00Z';
            }
            if ($page === 2) {
                $reply['data']['endpoints'] = [[
                    'identifier' => 'locations', 'role' => 'SENDER',
                    'url' => 'https://partner.example/ocpi/2.2.1/locations',
                ]];
            }

            return Http::response($reply, 200, [
                'X-Request-ID' => $request->header('X-Request-ID')[0],
                'X-Correlation-ID' => $request->header('X-Correlation-ID')[0],
            ]);
        });
        try {
            app(PartnerClient::class)->negotiate($provider);
            $this->fail('A year-zero peer envelope was accepted.');
        } catch (OcpiException $error) {
            $this->assertSame('Operator OCPI response was unsuccessful or malformed.', $error->getMessage());
        }
        Http::assertSentCount($invalidPage);
        $provider->refresh();
        $this->assertNull($provider->version);
        $this->assertNull($provider->negotiated_at);
        $this->assertSame(0, $provider->authorization_revision);
        $this->assertDatabaseCount('ocpi_records', 0);
    }

    #[TestWith(['0000-01-01T00:00:00Z'])]
    #[TestWith(['0001-01-01T00:00:00+14:00'])]
    #[TestWith(['9999-12-31T23:59:59-14:00'])]
    public function test_invalid_utc_window_bounds_are_rejected_before_partner_traffic(string $date): void
    {
        $provider = $this->fixture();
        config([
            'ocpi.connections.trace-contract.managed_credentials' => false,
        ]);
        $provider->update(['version' => '2.2.1', 'endpoints' => [
            'sessions' => 'https://partner.example/ocpi/2.2.1/sessions',
        ]]);
        Http::fake();
        foreach (['date_from', 'date_to'] as $bound) {
            try {
                app(PartnerClient::class)->pull($provider, 'sessions', [$bound => $date]);
                $this->fail('An out-of-range UTC source window was accepted.');
            } catch (OcpiException $error) {
                $this->assertSame('Invalid OCPI source window timestamp.', $error->getMessage());
            }
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('ocpi_records', 0);
    }

    #[TestWith(['2026-01-01T00:00:00Z', true])]
    #[TestWith(['2025-12-31T23:59:59Z', false])]
    #[TestWith(['2026-02-01T00:00:00Z', false])]
    public function test_negotiated_endpoint_bounds_constrain_returned_records(string $timestamp, bool $accepted): void
    {
        $provider = $this->fixture();
        config(['ocpi.connections.trace-contract.managed_credentials' => false]);
        $url = 'https://partner.example/ocpi/2.2.1/sessions?date_from=2026-01-01T00%3A00%3A00Z&date_to=2026-02-01T00%3A00%3A00Z';
        $provider->update(['version' => '2.2.1', 'endpoints' => ['sessions' => $url]]);
        Http::fake(fn () => Http::response([
            'status_code' => 1000, 'timestamp' => now()->toISOString(),
            'data' => [['id' => 'synthetic-session', 'last_updated' => $timestamp]],
        ]));
        if ($accepted) {
            $records = app(PartnerClient::class)->pull($provider, 'sessions');
            $this->assertSame($timestamp, $records[0]['last_updated']);
        } else {
            try {
                app(PartnerClient::class)->pull($provider, 'sessions');
                $this->fail('A source record escaped its negotiated date window.');
            } catch (OcpiException $error) {
                $this->assertSame('Partner source record violated the requested OCPI date window.', $error->getMessage());
            }
        }
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ocpi_records', 0);
    }

    #[TestWith(['date_from=0000-01-01T00%3A00%3A00Z', 'Invalid OCPI source window timestamp.'])]
    #[TestWith(['DATE_FROM=2026-01-01T00%3A00%3A00Z', 'Negotiated endpoint contains an ambiguous source-window bound.'])]
    #[TestWith(['date_from=2026-02-01T00%3A00%3A00Z&date_to=2026-01-01T00%3A00%3A00Z', 'OCPI source window must have a later exclusive end.'])]
    public function test_invalid_negotiated_bounds_are_rejected_before_network_io(string $query, string $message): void
    {
        $provider = $this->fixture();
        config(['ocpi.connections.trace-contract.managed_credentials' => false]);
        $provider->update(['version' => '2.2.1', 'endpoints' => [
            'sessions' => 'https://partner.example/ocpi/2.2.1/sessions?'.$query,
        ]]);
        Http::fake();
        try {
            app(PartnerClient::class)->pull($provider, 'sessions');
            $this->fail('An invalid negotiated source window was accepted.');
        } catch (OcpiException $error) {
            $this->assertSame($message, $error->getMessage());
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('ocpi_records', 0);
    }

    public function test_production_mode_requires_both_peer_credential_trace_echoes(): void
    {
        $provider = $this->fixture();
        Http::fake(fn ($request) => Http::response($this->reply($request->url())));
        $original = app()->environment();
        try {
            app()->detectEnvironment(static fn () => 'production');
            try {
                app(CredentialExchange::class)->endpoint($provider, base64_encode('SYNTHETIC-NON-LIVE-BOOTSTRAP'));
                $this->fail('A headerless production peer was accepted.');
            } catch (OcpiException $error) {
                $this->assertStringContainsString('credentials request failed', $error->getMessage());
            }
        } finally {
            app()->detectEnvironment(static fn () => $original);
        }

        Http::assertSentCount(1);
        $this->assertDatabaseCount('ocpi_credential_operations', 0);
    }
}
