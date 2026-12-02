<?php

namespace App\Http\Controllers;

use App\Models\Charging\ConnectorMapping;
use App\Models\Station;
use App\Models\User;
use App\Models\VendorOps\VendorCharger;
use App\Models\VendorOps\VendorCompany;
use App\Models\VendorOps\VendorCompanyReview;
use App\Models\VendorOps\VendorCompanyStaff;
use App\Models\VendorOps\VendorConnector;
use App\Models\VendorOps\VendorKycDocument;
use App\Models\VendorOps\VendorSite;
use App\Security\AdminTransactionAuthority;
use App\Services\VendorOps\VendorAccess;
use App\Services\VendorOps\VendorCreation;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use League\Flysystem\UnableToReadFile;
use RuntimeException;

class VendorOpsController extends Controller
{
    public function __construct(private VendorAccess $access) {}

    public function companies(Request $r)
    {
        return DB::transaction(function () use ($r) {
            $actor = VendorAccess::currentStaffActor($r->user());
            $r->validate(['page' => 'sometimes|integer|min:1|max:100000']);
            $query = VendorCompany::query();
            if ($actor->role !== 'admin') {
                $query->where(function ($q) use ($actor) {
                    $q->where('owner_id', $actor->id);
                    if ($actor->hasVerifiedEmail()) {
                        $q->orWhereIn('id', VendorAccess::whereValidNonemptyPermissions(
                            VendorCompanyStaff::where('user_id', $actor->id)
                                ->where('status', 'active')->whereNull('admin_revoked_at')
                        )->select('company_id'));
                    }
                });
            }

            // Inventory-only staff need a company picker, but membership alone
            // does not grant company.read. Keep private company/KYC data out.
            $page = $query->orderByDesc('id')->paginate(25)->through(function (VendorCompany $company) use ($actor) {
                $capabilities = $this->access->capabilities($actor, $company);
                if (! $capabilities['company_read']) {
                    return [
                        'id' => $company->id,
                        'legal_name' => $company->legal_name,
                        'country' => $company->country,
                        'status' => $company->status,
                        'capabilities' => $capabilities,
                        'restricted_directory_entry' => true,
                    ];
                }

                return $company->toArray() + ['capabilities' => $capabilities];
            });

            return response()->json($page)->header('Cache-Control', 'no-store, private');
        });
    }

    public function createCompany(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['customer', 'vendor']), 403);

        return app(VendorCreation::class)->perform($r, 'company', fn () => $this->createCompanyOnce($r));
    }

    private function createCompanyOnce(Request $r)
    {
        abort_unless(in_array($r->user()->role, ['customer', 'vendor']), 403);
        $v = $r->validate(['legal_name' => 'required|string|max:150', 'country' => 'required|string|size:2|exists:regions,country', 'trade_license_number' => 'required|string|max:100', 'license_expires_on' => 'required|date_format:Y-m-d|after:today']);

        return DB::transaction(function () use ($r, $v) {
            $c = VendorCompany::create($v + ['owner_id' => $r->user()->id]);
            $this->access->audit($r->user(), 'company.created', $c->id);

            return response()->json($c, 201);
        });
    }

    public function company(Request $r, VendorCompany $company)
    {
        return DB::transaction(function () use ($r, $company) {
            $actor = VendorAccess::currentStaffActor($r->user());
            // Route binding can precede a change of company ownership or KYC
            // status. Work from the live locked company throughout this read.
            $company = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $this->access->require($actor, $company);

            $readiness = null;
            if ($company->owner_id === $actor->id || $actor->role === 'admin') {
                $editable = in_array($company->status, ['draft', 'changes_requested', 'rejected'], true);
                $licenseValid = $this->access->licenseValid($company);
                $licenseEvidence = VendorKycDocument::where('company_id', $company->id)
                    ->where('kind', 'trade_license')->orderByDesc('id')->first();

                // Presence alone is not evidence of a usable encrypted file.
                // Show owners a reliable readiness hint without disclosing
                // plaintext, hashes or private storage paths in the response.
                $evidenceValid = $licenseEvidence !== null
                    && $this->verifiedEvidenceContents($licenseEvidence) !== null;
                $readiness = [
                    'editable' => $editable,
                    'license_valid' => $licenseValid,
                    'trade_license_present' => $licenseEvidence !== null,
                    'trade_license_integrity_valid' => $evidenceValid,
                    'can_submit' => $editable && $licenseValid && $evidenceValid,
                ];
            }

            return response()->json($company->toArray() + [
                'kyc_workflow_only' => true,
                'physical_control_enabled' => false,
                'capabilities' => $this->access->capabilities($actor, $company),
                'submission_readiness' => $readiness,
            ])->header('Cache-Control', 'no-store, private');
        });
    }

    public function updateCompany(Request $r, VendorCompany $company)
    {
        $this->access->owner($r->user(), $company);
        $v = $r->validate(['legal_name' => 'sometimes|required|string|max:150', 'country' => 'sometimes|required|string|size:2|exists:regions,country', 'trade_license_number' => 'sometimes|required|string|max:100', 'license_expires_on' => 'sometimes|required|date_format:Y-m-d|after:today']);

        return DB::transaction(function () use ($r, $company, $v) {
            $c = $this->currentOwnedCompany($r, $company);
            abort_unless(in_array($c->status, ['draft', 'changes_requested', 'rejected']), 409, 'Submitted or approved company details cannot change.');
            $c->update($v);
            $this->access->audit($r->user(), 'company.updated', $c->id);

            return $c;
        });
    }

    /** Authorize an owner against the locked current row, not a route snapshot. */
    private function currentOwnedCompany(Request $request, VendorCompany $company): VendorCompany
    {
        $current = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
        $this->access->owner($request->user(), $current);

        return $current;
    }

    /**
     * Resolve privileged KYC reads against the current reviewer and company,
     * never an authorization decision cached by route-model binding.
     * Call only while an enclosing database transaction is active.
     */
    private function currentKycReader(Request $r, VendorCompany $company): array
    {
        $snapshot = $r->user();
        abort_unless($snapshot instanceof User, 404);
        $isAdmin = $snapshot->role === 'admin';
        if ($isAdmin) {
            AdminTransactionAuthority::requireCurrent($snapshot);
        }

        $currentCompany = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
        abort_unless($isAdmin || $currentCompany->owner_id === $snapshot->id, 404);

        return [$currentCompany, $isAdmin];
    }

    public function reviews(Request $r, VendorCompany $company)
    {
        return DB::transaction(function () use ($r, $company) {
            [$currentCompany, $isAdmin] = $this->currentKycReader($r, $company);
            $r->validate(['page' => 'sometimes|integer|min:1|max:100000']);
            $history = VendorCompanyReview::where('company_id', $currentCompany->id)
                ->orderBy('id')->paginate(25);
            if ($isAdmin) {
                // Confidential reviewer notes must never be disclosed or
                // positively audited for a revoked/rotated Admin session.
                $this->access->audit($r->user(), 'review.history_viewed', $currentCompany->id);
            }

            return response()->json($history)->header('Cache-Control', 'no-store, private');
        });
    }

    private function operationalWrite(Request $r, VendorCompany $company): VendorCompany
    {
        $company = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
        $this->access->require($r->user(), $company, 'inventory.write');
        $this->access->operational($company);

        return $company;
    }

    public function documents(Request $r, VendorCompany $company)
    {
        return DB::transaction(function () use ($r, $company) {
            [$currentCompany, $isAdmin] = $this->currentKycReader($r, $company);
            $r->validate(['page' => 'sometimes|integer|min:1|max:100000']);
            $metadata = VendorKycDocument::where('company_id', $currentCompany->id)
                ->orderBy('id')->paginate(25);
            if ($isAdmin) {
                // Metadata access is auditable without exposing encrypted
                // file paths or stored document fingerprints.
                $this->access->audit($r->user(), 'document.metadata_viewed', $currentCompany->id);
            }

            return response()->json($metadata)->header('Cache-Control', 'no-store, private');
        });
    }

    public function upload(Request $r, VendorCompany $company)
    {
        $this->access->owner($r->user(), $company);
        abort_unless(in_array($company->status, ['draft', 'changes_requested', 'rejected']), 409);

        return app(VendorCreation::class)->perform($r, 'document:'.$company->id, fn () => $this->uploadOnce($r, $company));
    }

    private function uploadOnce(Request $r, VendorCompany $company)
    {
        $this->access->owner($r->user(), $company);
        abort_unless(in_array($company->status, ['draft', 'changes_requested', 'rejected']), 409, 'Documents cannot change while submitted or approved.');
        $v = $r->validate(['kind' => 'required|in:trade_license,identity,agreement', 'document' => 'required|file|mimetypes:application/pdf,image/jpeg,image/png|max:5120']);
        $file = $r->file('document');
        $path = 'vendor-kyc/'.Str::uuid().'.enc';
        if (! Storage::disk('local')->put($path, Crypt::encryptString($file->getContent()))) {
            throw new RuntimeException('Unable to store KYC evidence.');
        }
        try {
            return DB::transaction(function () use ($r, $company, $v, $file, $path) {
                $c = $this->currentOwnedCompany($r, $company);
                abort_unless(in_array($c->status, ['draft', 'changes_requested', 'rejected']), 409);
                $d = VendorKycDocument::create(['company_id' => $c->id, 'uploaded_by' => $r->user()->id, 'kind' => $v['kind'], 'storage_path' => $path, 'mime_type' => $file->getMimeType(), 'size_bytes' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath())]);
                $this->access->audit($r->user(), 'document.uploaded', $d->id);

                return response()->json($d, 201);
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
    }

    public function download(Request $r, VendorCompany $company, VendorKycDocument $document)
    {
        $result = DB::transaction(function () use ($r, $company, $document) {
            [$currentCompany] = $this->currentKycReader($r, $company);
            $currentDocument = VendorKycDocument::whereKey($document->id)
                ->lockForUpdate()->firstOrFail();
            abort_unless($currentDocument->company_id === $currentCompany->id, 404);

            $contents = $this->verifiedEvidenceContents($currentDocument);
            if ($contents === null) {
                // Preserve a durable denial audit outside this transaction:
                // throwing inside it would roll the audit back.
                return ['corrupt' => $currentDocument];
            }

            // The live reviewer, live company/document relationship, file
            // integrity and successful-view audit share one transaction.
            $this->access->audit($r->user(), 'document.downloaded', $currentDocument->id);

            return ['document' => $currentDocument, 'contents' => $contents];
        });

        if (isset($result['corrupt'])) {
            $this->rejectCorruptEvidence($r, $result['corrupt']);
        }

        $document = $result['document'];
        $extension = match ($document->mime_type) {
            'image/png' => 'png', 'image/jpeg' => 'jpg', default => 'pdf',
        };

        return response($result['contents'], 200, [
            'Content-Type' => $document->mime_type,
            'Content-Disposition' => 'attachment; filename="kyc-document-'.$document->id.'.'.$extension.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function rejectCorruptEvidence(Request $request, VendorKycDocument $document): never
    {
        // Audit the access attempt without exposing file paths, user-provided
        // document contents, stored digests or cross-tenant evidence.
        $this->access->audit($request->user(), 'document.integrity_failed', $document->id);
        abort(409, 'KYC document is unavailable or has failed integrity verification.');
    }

    /**
     * Authentication of ciphertext alone does not bind it to a KYC record.
     * Verify the original upload digest and length before releasing evidence
     * or accepting it as a basis for an Admin KYC approval.
     */
    private function verifiedEvidenceContents(VendorKycDocument $document): ?string
    {
        try {
            $encrypted = Storage::disk('local')->get($document->getRawOriginal('storage_path'));
            if (! is_string($encrypted) || $encrypted === '') {
                return null;
            }
            $contents = Crypt::decryptString($encrypted);
        } catch (DecryptException|UnableToReadFile) {
            return null;
        }

        if (! hash_equals((string) $document->sha256, hash('sha256', $contents))
            || (int) $document->size_bytes !== strlen($contents)) {
            return null;
        }

        return $contents;
    }

    public function submit(Request $r, VendorCompany $company)
    {
        $this->access->owner($r->user(), $company);

        $result = DB::transaction(function () use ($r, $company) {
            $c = $this->currentOwnedCompany($r, $company);
            $alreadySubmitted = $c->status === 'submitted';
            abort_unless($alreadySubmitted || in_array($c->status, ['draft', 'changes_requested', 'rejected'], true), 409);
            if (! $alreadySubmitted) {
                abort_unless($this->access->licenseValid($c), 422, 'Trade license has expired.');
            }
            $licenseEvidence = VendorKycDocument::where('company_id', $c->id)
                ->where('kind', 'trade_license')->orderByDesc('id')->lockForUpdate()->first();
            abort_unless($licenseEvidence, 422, 'Upload a trade-license document before submitting.');

            if ($this->verifiedEvidenceContents($licenseEvidence) === null) {
                // Do not claim a submission exists without recoverable
                // evidence. Persist the denial audit outside the transaction.
                return ['integrity_failure' => $licenseEvidence->id];
            }

            if ($alreadySubmitted) {
                // A retry must not bypass the evidence-integrity gate, nor
                // fabricate a second submission event for an intact record.
                return response()->json($c);
            }

            $c->update(['status' => 'submitted', 'review_reason' => null]);
            $this->access->audit($r->user(), 'company.submitted', $c->id);

            return response()->json($c);
        });

        if (is_array($result) && isset($result['integrity_failure'])) {
            // Audit by the locked document identifier without an unnecessary
            // post-transaction lookup that could race with document cleanup.
            $this->access->audit($r->user(), 'document.integrity_failed', (int) $result['integrity_failure']);
            abort(409, 'KYC document is unavailable or has failed integrity verification.');
        }

        return $result;
    }

    public function review(Request $r, VendorCompany $company)
    {
        $actor = $r->user();
        abort_unless($actor instanceof User && $actor->role === 'admin'
            && $actor->account_status === 'active', 403);
        // Validate the persisted explanation even without global input trimming.
        // The Admin UI requires an explanatory note; enforce the same
        // minimum on direct API calls before any transition or audit writes.
        // Check the minimum against the persisted explanation, not a
        // whitespace-padded pre-normalization value. The endpoint must
        // remain safe if framework TrimStrings middleware is disabled.
        if (is_string($r->input('reason'))) {
            $r->merge(['reason' => trim($r->input('reason'))]);
        }
        $v = $r->validate([
            'status' => 'required|in:approved,rejected,changes_requested,suspended',
            'reason' => 'required|string|min:10|max:2000',
        ]);

        $result = DB::transaction(function () use ($r, $company, $v, $actor) {
            // The middleware authenticated a snapshot. A suspended, demoted
            // or credential-rotated reviewer must not finish a privileged
            // decision using that now-stale snapshot. Lock the current actor
            // before any company/owner rows to serialize revocation vs review.
            $reviewer = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($reviewer->role === 'admin' && $reviewer->account_status === 'active', 403);
            abort_unless((int) $reviewer->auth_epoch === (int) $actor->auth_epoch
                && hash_equals((string) $reviewer->password, (string) $actor->password),
                409, 'Administrator credentials changed. Sign in again.');

            $c = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
            // An Admin must not review a company they also own.
            // A role change can make a former vendor into an administrator.
            // Manual KYC decisions must remain independent of the applicant,
            // including rejection, suspension and subsequent reapproval.
            abort_if($c->owner_id === $r->user()->id, 403,
                'A separate administrator must review their own company.');
            $allowed = ['draft' => [], 'submitted' => ['approved', 'rejected', 'changes_requested'], 'changes_requested' => [], 'rejected' => [], 'approved' => ['suspended', 'changes_requested'], 'suspended' => ['approved', 'changes_requested']];
            abort_unless(in_array($v['status'], $allowed[$c->status]), 409, 'Invalid review transition.');
            $owner = null;
            if ($v['status'] === 'approved') {
                // Review UI checks are advisory. Enforce these invariants
                // again under locks for direct API requests and stale queues.
                $owner = User::whereKey($c->owner_id)->lockForUpdate()->firstOrFail();
                abort_unless($owner->account_status === 'active', 409, 'Owner account is suspended.');
                // Approval may promote a customer to vendor. Require the
                // applicant to prove mailbox ownership before that grant.
                abort_unless($owner->hasVerifiedEmail(), 409,
                    'Owner email must be verified before company approval.');
                abort_unless($this->access->licenseValid($c), 422, 'Trade license has expired.');
                $licenseEvidence = VendorKycDocument::where('company_id', $c->id)
                    ->where('kind', 'trade_license')->orderByDesc('id')->lockForUpdate()->first();
                abort_unless($licenseEvidence, 422, 'Trade-license evidence is required for approval.');

                if ($this->verifiedEvidenceContents($licenseEvidence) === null) {
                    // Return a failure marker before any review/status write.
                    // Audit after the transaction so denial remains recorded.
                    return ['integrity_failure' => $licenseEvidence->id];
                }
            }
            VendorCompanyReview::create([
                'company_id' => $c->id,
                'reviewer_id' => $r->user()->id,
                'from_status' => $c->status,
                'to_status' => $v['status'],
                'reason' => $v['reason'],
                'created_at' => now(),
            ]);
            $c->update([
                'status' => $v['status'],
                'review_reason' => $v['reason'],
                'reviewed_by' => $r->user()->id,
                'reviewed_at' => now(),
            ]);
            if ($owner && $owner->role === 'customer') {
                // Eloquent fires the role-change security epoch hook; a raw
                // UPDATE would let a prior customer session gain vendor rights.
                $owner->role = 'vendor';
                $owner->save();
            }
            $this->access->audit($r->user(), 'company.'.$v['status'], $c->id);

            return response()->json($c->toArray() + ['kyc_workflow_only' => true, 'physical_control_enabled' => false, 'capabilities' => $this->access->capabilities($r->user(), $c)]);
        });

        if (is_array($result) && isset($result['integrity_failure'])) {
            $this->access->audit($r->user(), 'document.integrity_failed', (int) $result['integrity_failure']);
            abort(409, 'KYC document is unavailable or has failed integrity verification.');
        }

        return $result;
    }

    public function staff(Request $r, VendorCompany $company)
    {
        return DB::transaction(function () use ($r, $company) {
            VendorAccess::currentStaffActor($r->user());
            $current = $this->currentOwnedCompany($r, $company);
            $r->validate(['page' => 'sometimes|integer|min:1|max:100000']);
            $page = VendorCompanyStaff::where('company_id', $current->id)
                ->orderByDesc('id')->paginate(25)->through(function (VendorCompanyStaff $membership) {
                    $scopes = VendorAccess::storedPermissions($membership);

                    return array_replace($membership->toArray(), [
                        'permissions' => $scopes ?? [],
                        'permissions_integrity' => $scopes !== null,
                    ]);
                });

            return response()->json($page)->header('Cache-Control', 'no-store, private');
        }, 3);
    }

    public function invite(Request $r, VendorCompany $company)
    {
        $this->access->owner($r->user(), $company);
        // An invitation can contain at most the supported unique
        // scopes. Reject oversized/duplicate input before any grant or audit
        // write, consistent with the staff-permission editing endpoint.
        $v = $r->validate([
            'email' => 'required|email',
            'permissions' => 'required|array|min:1|max:'.count(VendorAccess::PERMISSIONS),
            'permissions.*' => ['required', 'distinct', Rule::in(VendorAccess::PERMISSIONS)],
        ]);
        DB::transaction(function () use ($r, $company, $v) {
            $actor = VendorAccess::currentStaffActor($r->user());
            $current = $this->currentOwnedCompany($r, $company);
            $u = User::where('email', $v['email'])->lockForUpdate()->first();
            if ($u && $u->id !== $current->owner_id && $u->account_status === 'active' && in_array($u->role, ['customer', 'vendor'], true)) {
                $digest = VendorAccess::invitationMailbox($u);
                $existing = VendorCompanyStaff::where('company_id', $company->id)->where('user_id', $u->id)->lockForUpdate()->first();
                abort_if($existing?->admin_revoked_at !== null, 409,
                    'Staff access is under an administrator security hold.');
                if (! $existing) {
                    VendorCompanyStaff::create(['company_id' => $company->id, 'user_id' => $u->id,
                        'permissions' => array_values(array_unique($v['permissions'])), 'invited_email_digest' => $digest]);
                    $this->access->audit($actor, 'staff.invited', $company->id);
                } elseif ($existing->status === 'revoked' || ($existing->status === 'invited'
                    && ($existing->invited_email_digest === null || ! VendorAccess::invitationMatchesMailbox($existing, $u)))) {
                    $existing->update(['status' => 'invited', 'permissions' => array_values(array_unique($v['permissions'])),
                        'invited_email_digest' => $digest, 'invitation_version' => $existing->invitation_version + 1, 'accepted_at' => null]);
                    $this->access->audit($actor, 'staff.invited', $company->id);
                }
                // Repeating an existing pending or active invitation must not
                // fabricate a second security/audit event.
            }
        }, 3);

        return response()->json(['message' => 'Invitation recorded if the account is eligible.'], 202);
    }

    /**
     * A scope update never silently grants a new capability. Revoking the
     * active grant into 'invited' denies all staff access until the staff
     * member consents to the new version of the permission set.
     */
    public function updateStaffPermissions(Request $r, VendorCompany $company, VendorCompanyStaff $membership)
    {
        $this->access->owner($r->user(), $company);
        abort_unless($membership->company_id === $company->id, 404);
        $v = $r->validate([
            'expected_version' => 'required|integer|min:1',
            'permissions' => 'required|array|min:1|max:'.count(VendorAccess::PERMISSIONS),
            'permissions.*' => ['required', 'distinct', Rule::in(VendorAccess::PERMISSIONS)],
        ]);
        $desired = array_values($v['permissions']);

        return DB::transaction(function () use ($r, $company, $membership, $v, $desired) {
            $actor = VendorAccess::currentStaffActor($r->user());
            $this->currentOwnedCompany($r, $company);
            $grant = VendorCompanyStaff::whereKey($membership->id)
                ->where('company_id', $company->id)
                ->lockForUpdate()->firstOrFail();
            abort_if($grant->admin_revoked_at !== null, 409,
                'Staff access is under an administrator security hold.');
            abort_unless(in_array($grant->status, ['active', 'invited'], true), 409,
                'A revoked membership must be re-invited.');
            abort_unless($grant->invitation_version === (int) $v['expected_version'], 409,
                'Staff permissions changed. Refresh before editing.');

            $oldScopes = VendorAccess::storedPermissions($grant);
            if ($oldScopes !== null) {
                sort($oldScopes);
            }
            $newScopes = $desired;
            sort($newScopes);
            abort_if($oldScopes === $newScopes, 422,
                'Choose a different permission set.');

            // A former active grant is immediately denied by VendorAccess;
            // a new invitation_version prevents stale acceptance replay.
            $grant->update([
                'permissions' => $desired,
                'status' => 'invited',
                'accepted_at' => null,
                'invitation_version' => $grant->invitation_version + 1,
            ]);
            $this->access->audit($actor, 'staff.permissions_changed', $grant->id);

            return response()->json([
                'id' => $grant->id,
                'status' => 'invited',
                'permissions' => $grant->permissions,
                'invitation_version' => $grant->invitation_version,
                'requires_acceptance' => true,
            ])->header('Cache-Control', 'no-store, private');
        });
    }

    public function invitations(Request $r)
    {
        return DB::transaction(function () use ($r) {
            $actor = VendorAccess::currentStaffActor($r->user());
            // Invitations disclose company names; use current mailbox proof.
            abort_unless($actor->hasVerifiedEmail(), 403,
                'Verify your email before viewing company staff invitations.');
            $r->validate(['page' => 'sometimes|integer|min:1|max:100000']);
            $page = VendorAccess::whereValidNonemptyPermissions(
                VendorCompanyStaff::where('user_id', $actor->id)->where('status', 'invited')->whereNull('admin_revoked_at')
                    ->where(fn ($scope) => $scope->whereNull('invited_email_digest')
                        ->orWhere('invited_email_digest', VendorAccess::invitationMailbox($actor)))
            )->orderByDesc('id')->paginate(25);
            $companies = VendorCompany::whereIn('id', $page->getCollection()->pluck('company_id'))->get(['id', 'legal_name', 'country'])->keyBy('id');

            return response()->json($page->through(fn ($membership) => $membership->toArray() + [
                'company' => $companies->get($membership->company_id),
            ]))->header('Cache-Control', 'no-store, private');
        }, 3);
    }

    public function accept(Request $r, VendorCompanyStaff $membership)
    {
        abort_unless($membership->user_id === $r->user()->id, 404);
        $v = $r->validate(['expected_version' => 'required|integer|min:1']);

        return DB::transaction(function () use ($r, $membership, $v) {
            // A staff invitation is an email-identity grant. Check the
            // currently persisted mailbox proof under an account lock so an
            // unverified registration cannot claim another person's invite.
            $account = VendorAccess::currentStaffActor($r->user());
            abort_unless($account->hasVerifiedEmail(), 409,
                'Verify your email before accepting company staff permissions.');
            $m = VendorCompanyStaff::whereKey($membership->id)->lockForUpdate()->firstOrFail();
            // A reassigned invite must not be accepted using an obsolete
            // route-bound membership from the previous recipient.
            abort_unless($m->user_id === $account->id, 404);
            abort_unless(in_array($m->status, ['invited', 'active']), 409);
            abort_if($m->admin_revoked_at !== null, 409, 'Staff access is under an administrator security hold.');
            abort_unless($m->invitation_version === (int) $v['expected_version'], 409, 'Invitation scopes changed; refresh and consent again.');
            abort_unless(VendorAccess::storedPermissions($m), 409, 'Invitation permission evidence is invalid; request a new invitation.');
            if ($m->status === 'active') {
                return $m;
            }
            abort_unless(VendorAccess::invitationMatchesMailbox($m, $account), 409,
                'Invitation mailbox changed; request a fresh invitation.');
            $m->update(['status' => 'active', 'accepted_at' => $m->accepted_at ?? now()]);
            $this->access->audit($account, 'staff.accepted', $m->id);

            return $m;
        });
    }

    public function revoke(Request $r, VendorCompany $company, VendorCompanyStaff $membership)
    {
        $this->access->owner($r->user(), $company);
        abort_unless($membership->company_id === $company->id, 404);

        return DB::transaction(function () use ($r, $company, $membership) {
            $actor = VendorAccess::currentStaffActor($r->user());
            $this->currentOwnedCompany($r, $company);
            $m = VendorCompanyStaff::whereKey($membership->id)
                ->where('company_id', $company->id)->lockForUpdate()->firstOrFail();
            if ($m->status !== 'revoked') {
                $m->update(['status' => 'revoked', 'invitation_version' => $m->invitation_version + 1]);
                $this->access->audit($actor, 'staff.revoked', $m->id);
            }
            // A repeated revoke is idempotent and must not create a false
            // second permission-change event.

            return response()->noContent();
        });
    }

    public function catalogStations(Request $r, VendorCompany $company)
    {
        $this->access->require($r->user(), $company, 'inventory.write');
        $v = $r->validate(['q' => 'sometimes|string|max:100']);

        return Station::where('vendor_id', $company->owner_id)->where('country', $company->country)->whereIn('source', ['simulator', 'direct_unverified'])
            ->whereNotIn('id', VendorSite::whereNotNull('station_id')->select('station_id'))
            ->when(isset($v['q']), fn ($q) => $q->where('name', 'like', '%'.$v['q'].'%'))
            ->orderByDesc('id')->paginate(25)->through(fn ($s) => $s->only(['id', 'name', 'country', 'timezone', 'latitude', 'longitude']));
    }

    public function sites(Request $r, VendorCompany $company)
    {
        $this->access->require($r->user(), $company, 'inventory.read');

        return VendorSite::where('company_id', $company->id)->paginate(25);
    }

    public function createSite(Request $r, VendorCompany $company)
    {
        $this->access->require($r->user(), $company, 'inventory.write');
        $this->access->operational($company);

        return app(VendorCreation::class)->perform($r, 'site:'.$company->id, fn () => $this->createSiteOnce($r, $company));
    }

    private function createSiteOnce(Request $r, VendorCompany $company)
    {
        $this->access->require($r->user(), $company, 'inventory.write');
        $this->access->operational($company);
        $v = $r->validate(['name' => 'required|string|max:150', 'country' => 'required|string|size:2|exists:regions,country', 'timezone' => 'required|timezone', 'address' => 'required|string|max:300', 'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180', 'station_id' => 'nullable|integer|unique:vendor_sites,station_id']);
        if (isset($v['station_id'])) {
            abort_unless(Station::whereKey($v['station_id'])->where('vendor_id', $company->owner_id)->where('country', $v['country'])->exists(), 404);
        }

        return DB::transaction(function () use ($r, $company, $v) {
            if (isset($v['station_id'])) {
                $station = Station::whereKey($v['station_id'])->lockForUpdate()->firstOrFail();
                abort_unless($station->vendor_id === $company->owner_id && $station->country === $v['country'], 404);
                abort_if(VendorSite::where('station_id', $station->id)->exists(), 409, 'Station is already linked to a company site.');
            }
            $company = $this->operationalWrite($r, $company);
            $s = VendorSite::create($v + ['company_id' => $company->id]);
            $this->access->audit($r->user(), 'site.created', $s->id);

            return response()->json($s, 201);
        });
    }

    public function chargers(Request $r, VendorCompany $company, VendorSite $site)
    {
        $this->access->require($r->user(), $company, 'inventory.read');
        abort_unless($site->company_id === $company->id, 404);

        return VendorCharger::where('site_id', $site->id)->paginate(25);
    }

    public function createCharger(Request $r, VendorCompany $company, VendorSite $site)
    {
        $this->access->require($r->user(), $company, 'inventory.write');
        $this->access->operational($company);
        abort_unless($site->company_id === $company->id, 404);

        return app(VendorCreation::class)->perform($r, 'charger:'.$company->id.':'.$site->id, fn () => $this->createChargerOnce($r, $company, $site));
    }

    private function createChargerOnce(Request $r, VendorCompany $company, VendorSite $site)
    {
        $this->access->require($r->user(), $company, 'inventory.write');
        $this->access->operational($company);
        abort_unless($site->company_id === $company->id, 404);
        $v = $r->validate(['asset_reference' => ['required', 'string', 'max:80', Rule::unique('vendor_chargers')->where('company_id', $company->id)], 'manufacturer' => 'required|string|max:100', 'model' => 'required|string|max:100', 'serial_number' => 'nullable|string|max:100', 'ocpp_protocol' => 'nullable|in:1.6,2.0.1', 'source' => 'required|in:discovery,simulator,direct_unverified,partner_unverified']);

        return DB::transaction(function () use ($r, $company, $site, $v) {
            $company = $this->operationalWrite($r, $company);
            $c = VendorCharger::create($v + ['company_id' => $company->id, 'site_id' => $site->id]);
            $this->access->audit($r->user(), 'charger.created', $c->id);

            return response()->json($c->toArray() + ['availability' => 'unknown', 'remote_control_enabled' => false], 201);
        });
    }

    public function connectors(Request $r, VendorCompany $company, VendorCharger $charger)
    {
        $this->access->require($r->user(), $company, 'inventory.read');
        abort_unless($charger->company_id === $company->id, 404);

        $page = VendorConnector::where('charger_id', $charger->id)->paginate(25);
        $maps = ConnectorMapping::whereIn('connector_id', $page->getCollection()->pluck('id'))->get()->keyBy('connector_id');

        return $page->through(fn ($c) => $c->toArray() + ['availability' => 'unknown', 'remote_control_enabled' => false, 'canonical_mapping_id' => $maps->get($c->id)?->id]);
    }

    public function createConnector(Request $r, VendorCompany $company, VendorCharger $charger)
    {
        $this->access->require($r->user(), $company, 'inventory.write');
        $this->access->operational($company);
        abort_unless($charger->company_id === $company->id, 404);

        return app(VendorCreation::class)->perform($r, 'connector:'.$company->id.':'.$charger->id, fn () => $this->createConnectorOnce($r, $company, $charger));
    }

    private function createConnectorOnce(Request $r, VendorCompany $company, VendorCharger $charger)
    {
        $this->access->require($r->user(), $company, 'inventory.write');
        $this->access->operational($company);
        abort_unless($charger->company_id === $company->id, 404);
        $v = $r->validate(['connector_number' => ['required', 'integer', 'between:1,100', Rule::unique('vendor_connectors')->where('charger_id', $charger->id)], 'connector_type' => 'required|in:CCS2,Type2,CHAdeMO', 'max_power_kw' => 'required|integer|between:1,1000']);

        return DB::transaction(function () use ($r, $company, $charger, $v) {
            $this->operationalWrite($r, $company);
            $c = VendorConnector::create($v + ['charger_id' => $charger->id]);
            $this->access->audit($r->user(), 'connector.created', $c->id);

            return response()->json($c->toArray() + ['availability' => 'unknown', 'remote_control_enabled' => false], 201);
        });
    }

    public function maintenance(Request $r, VendorCompany $company, VendorCharger $charger, VendorConnector $connector)
    {
        $this->access->require($r->user(), $company, 'inventory.write');
        abort_unless($charger->company_id === $company->id && $connector->charger_id === $charger->id, 404);
        $v = $r->validate(['maintenance_blocked' => 'required|boolean', 'maintenance_reason' => 'required|string|max:1000']);

        return DB::transaction(function () use ($r, $company, $connector, $v) {
            $company = VendorCompany::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $this->access->require($r->user(), $company, 'inventory.write');
            if (! $v['maintenance_blocked']) {
                $this->access->operational($company);
            }
            $connector->update($v);
            $this->access->audit($r->user(), 'connector.maintenance', $connector->id);

            return response()->json($connector->toArray() + ['availability' => 'unknown', 'remote_control_enabled' => false]);
        });
    }
}
