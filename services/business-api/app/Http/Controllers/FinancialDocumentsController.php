<?php

namespace App\Http\Controllers;

use App\Security\CurrentFinanceReader;
use App\Services\Commercial\Documents\FinancialDocuments;
use App\Services\Commercial\Documents\FinancialProfiles;
use App\Services\Commercial\Documents\FinancialSources;
use App\Services\Configuration\PlatformLanguages;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FinancialDocumentsController extends Controller
{
    private function profileRow(object $row): array
    {
        $v = (array) $row;
        unset($v['request_key'], $v['fingerprint']);

        return $v + ['legal_review' => 'UNVERIFIED_ADMIN_DISCLOSURE'];
    }

    public function profiles(Request $r)
    {
        return DB::transaction(function () use ($r) {
            $actor = app(CurrentFinanceReader::class)->requireCurrent($r);
            abort_unless($actor->role === 'admin', 403);

            $page = $r->validate(['page' => 'sometimes|integer|between:1,100000']);

            return response()->json(
                DB::table('financial_profile_versions')
                    ->orderByDesc('id')->paginate(25, ['*'], 'page', (int) ($page['page'] ?? 1))
                    ->through(fn ($row) => $this->profileRow($row))
            )->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function publish(Request $r, FinancialProfiles $profiles)
    {
        return DB::transaction(function () use ($r, $profiles) {
            $actor = app(CurrentFinanceReader::class)->requireCurrent($r);
            abort_unless($actor->role === 'admin', 403);
            $text = ['required', 'string', 'regex:/^[^\\x00-\\x1F\\x7F]*$/u'];
            // Validation must follow current Admin authority. A revoked
            // issuer editor cannot learn country/tax field policy by
            // supplying a malformed private form to a stale browser.
            $v = $r->validate([
                'vendor_id' => 'nullable|integer|min:1',
                'country' => ['required', 'regex:/^[A-Z]{2}$/D'],
                'currency' => ['required', 'regex:/^[A-Z]{3}$/D'],
                'minor_units' => 'required|integer|between:0,3',
                'legal_name' => [...$text, 'max:160'],
                'legal_name_ar' => [...$text, 'max:160'],
                'address' => [...$text, 'max:500'],
                'address_ar' => [...$text, 'max:500'],
                'tax_registration' => [
                    'nullable', 'string', 'max:80',
                    'regex:/^[^\\x00-\\x1F\\x7F]*$/u',
                ],
                'effective_from' => 'required|date',
                'idempotency_key' => 'required|string|max:100',
            ]);
            $v['effective_from'] = CarbonImmutable::parse(
                $v['effective_from']
            )->utc()->toDateTimeString();

            return response()->json(
                $this->profileRow($profiles->publish($actor, $v)), 201
            )->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function index(Request $r, FinancialDocuments $documents)
    {
        return DB::transaction(function () use ($r, $documents) {
            $actor = app(CurrentFinanceReader::class)->requireCurrent($r);
            $v = $r->validate([
                'source_kind' => [
                    'sometimes', Rule::in(array_keys(FinancialSources::TABLES)),
                ],
                'source_id' => ['sometimes', 'bail', 'regex:/\A[1-9][0-9]{0,15}\z/', 'integer', 'max:9007199254740991'],
                'page' => 'sometimes|integer|between:1,100000',
            ]);
            $query = DB::table('financial_documents');
            if ($actor->role !== 'admin') {
                $query->where(function ($q) use ($actor) {
                    $q->where(function ($owned) use ($actor) {
                        $owned->where('source_kind', '!=', 'corporate_statement')
                            ->where(function ($source) use ($actor) {
                                $source->where('user_id', $actor->id);
                                if ($actor->role === 'vendor') {
                                    $source->orWhere('vendor_id', $actor->id);
                                }
                            });
                    })->orWhere(function ($corporate) use ($actor) {
                        $corporate->where('source_kind', 'corporate_statement')
                            ->whereIn('source_id',
                                DB::table('corporate_statements as s')
                                    ->join('fleets as f', 'f.id', '=', 's.fleet_id')
                                    ->where('f.owner_id', $actor->id)
                                    ->select('s.id'));
                    });
                });
            }
            foreach (['source_kind', 'source_id'] as $key) {
                if (isset($v[$key])) {
                    $query->where($key, $v[$key]);
                }
            }

            return response()->json(
                $query->orderByDesc('id')->paginate(25, ['*'], 'page', (int) ($v['page'] ?? 1))
                    ->through(fn ($row) => $documents->metadata($row))
            )->header('Cache-Control', 'private, no-store');
        }, 3);
    }

    public function generate(Request $r, FinancialDocuments $documents)
    {
        // Verify current identity before parsing private source IDs. The
        // service independently locks and rechecks this same identity
        // inside its OWN encrypted-file/DB transaction. Do not wrap file
        // writes in an outer controller transaction: an unrelated response
        // formatting exception after the inner write could rollback DB
        // but strand private encrypted files outside the filesystem cleanup.
        $actor = DB::transaction(
            fn () => app(CurrentFinanceReader::class)->requireCurrent($r), 3
        );
        $v = $r->validate([
            'source_kind' => [
                'required', Rule::in(array_keys(FinancialSources::TABLES)),
            ],
            'source_id' => ['required', 'bail', 'regex:/\A[1-9][0-9]{0,15}\z/', 'integer', 'max:9007199254740991'],
            'locale' => ['required', PlatformLanguages::selectionRule()],
        ]);
        $row = $documents->generate(
            $actor, $v['source_kind'], (int) $v['source_id'], $v['locale']
        );

        return response()->json($documents->metadata($row, true), 201)
            ->header('Cache-Control', 'private, no-store');
    }

    /** Validate the original route text before any numeric coercion. */
    private function documentId(string $value): int
    {
        abort_unless(preg_match('/\A[1-9][0-9]{0,15}\z/', $value) === 1
            && (int) $value <= 9_007_199_254_740_991, 404);

        return (int) $value;
    }

    public function show(Request $r, string $document, FinancialDocuments $documents)
    {
        return DB::transaction(function () use ($r, $document, $documents) {
            $actor = app(CurrentFinanceReader::class)->requireCurrent($r);
            $document = $this->documentId($document);
            $record = $documents->access($actor, $document);

            $response = response()->json($documents->metadata($record, true))
                ->header('Cache-Control', 'private, no-store');
            $this->recordAccess($actor->id, $document, 'viewed');

            return $response;
        }, 3);
    }

    public function download(Request $r, string $document, string $format, FinancialDocuments $documents)
    {
        return DB::transaction(function () use ($r, $document, $format, $documents) {
            $actor = app(CurrentFinanceReader::class)->requireCurrent($r);
            $document = $this->documentId($document);
            $row = $documents->access($actor, $document);
            // The downloaded bytes are materialized under the SAME current
            // account lock, so a revoked model cannot read private files
            // after an authorization check but before the disk access.
            $bytes = $documents->bytes($row, $format);

            $response = response($bytes)
                ->header('Content-Type',
                    $format === 'pdf' ? 'application/pdf' : 'text/csv; charset=UTF-8')
                ->header('Content-Disposition',
                    'attachment; filename="'.$row->number.'-'.$row->locale.'.'.$format.'"')
                ->header('Cache-Control', 'private, no-store, max-age=0')
                ->header('Pragma', 'no-cache')
                ->header('X-Content-Type-Options', 'nosniff')
                ->header('X-Document-SHA256', $row->{$format.'_sha256'});
            $this->recordAccess($actor->id, $document, $format.'_prepared');

            return $response;
        }, 3);
    }

    /** Only successful authorized preparation, not proof of client receipt. */
    private function recordAccess(int $actor, int $document, string $action): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actor,
            'action' => 'finance.private_test_document_'.$action,
            'subject' => (string) $document,
            'created_at' => now(),
        ]);
    }
}
