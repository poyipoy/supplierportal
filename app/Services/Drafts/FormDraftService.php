<?php

namespace App\Services\Drafts;

use App\Exceptions\BusinessRuleException;
use App\Models\FormDraft;
use App\Models\FormDraftDocument;
use App\Models\GaClaim;
use App\Models\User;
use App\Services\FileSecurity\FileInspectionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Owner-only drafts for the claim, settlement and payment voucher forms.
 *
 * Saving uses loose rules (shape and length only); the authoritative rules run
 * when the user submits through the normal store endpoint. Draft files are
 * inspected with the destination domain profile, so promotion keeps the same
 * file_path and file_inspection_id (FileAccessGuard requires both to match).
 */
class FormDraftService
{
    private const PROFILES = [
        FormDraft::FORM_GA_CLAIM => 'ga',
        FormDraft::FORM_GA_SETTLEMENT => 'ga',
        FormDraft::FORM_PAYMENT_VOUCHER => 'payment_voucher',
    ];

    /** File fields per form and their maximum number of files. */
    private const FILE_FIELDS = [
        FormDraft::FORM_GA_CLAIM => ['supporting' => 'evidence_max_files'],
        FormDraft::FORM_GA_SETTLEMENT => ['settlement_receipt' => 'settlement_receipt_max_files', 'refund_proof' => 'refund_proof_max_files'],
        FormDraft::FORM_PAYMENT_VOUCHER => ['supporting' => 'evidence_max_files'],
    ];

    private const SCALARS = [
        FormDraft::FORM_GA_CLAIM => ['company_branch', 'employee_bank_account_id', 'claim_type', 'claim_date', 'amount', 'description', 'advance_category', 'upd_period', 'upd_npk'],
        FormDraft::FORM_GA_SETTLEMENT => ['realization_amount', 'refund_transfer_date', 'shortfall_bank_account_id', 'shortfall_note', 'remarks'],
        FormDraft::FORM_PAYMENT_VOUCHER => [
            'company_branch', 'payee_type', 'payee_supplier_hash', 'payee_employee_id', 'employee_bank_account_id', 'claim_type', 'advance_category',
            'voucher_date', 'reference_number', 'description', 'notes', 'dpp_amount', 'ppn_amount', 'pph_amount', 'bank_fee',
            'payee_name', 'npwp', 'bank_name', 'account_number', 'account_holder_name', 'upd_period', 'upd_npk',
        ],
    ];

    private const ENTERTAINMENT_FIELDS = ['given_on', 'type', 'type_note', 'venue_name', 'venue_address', 'amount', 'total_person', 'business_purpose', 'internal_participants'];

    private const RELATION_FIELDS = ['name', 'position', 'company', 'business_type'];

    private const UPD_FIELDS = ['item_date', 'claim_description', 'destination', 'eligibility_code', 'km_over_60', 'km_before', 'km_after', 'km_net', 'amount'];

    public function __construct(private FileInspectionService $files) {}

    /**
     * Create or update a draft. Returns the saved draft.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $uploads  request()->allFiles()
     * @param  list<string>  $keptIds  kept_document_ids[] values ("d:<id>")
     */
    public function save(User $actor, string $formKey, array $input, array $uploads, array $keptIds, ?FormDraft $draft = null, ?GaClaim $context = null): FormDraft
    {
        if (! in_array($formKey, FormDraft::FORMS, true)) {
            throw new BusinessRuleException(__('ga.drafts.invalid_form'));
        }
        if ($draft !== null) {
            Gate::forUser($actor)->authorize('update', $draft);
            if ($draft->form_key !== $formKey || (int) $draft->ga_claim_id !== (int) $context?->id) {
                abort(404);
            }
        }

        $payload = $this->sanitize($formKey, $input);
        if (strlen((string) json_encode($payload, JSON_THROW_ON_ERROR)) > (int) config('ga_claims.draft_payload_max_bytes', 65536)) {
            throw ValidationException::withMessages(['draft' => __('ga.drafts.too_large')]);
        }

        $newFiles = $this->collectUploads($formKey, $uploads);
        foreach ($newFiles as [$field, $file]) {
            $this->files->inspectUpload($file, self::PROFILES[$formKey], $field);
        }

        $written = [];
        $removedPaths = [];

        try {
            $saved = DB::transaction(function () use ($actor, $formKey, $payload, $newFiles, $keptIds, $draft, $context, &$written, &$removedPaths): FormDraft {
                if ($draft === null) {
                    $locked = $context !== null
                        ? FormDraft::where('user_id', $actor->id)->where('form_key', $formKey)->where('ga_claim_id', $context->id)->lockForUpdate()->first()
                        : null;
                    $locked ??= FormDraft::create([
                        'user_id' => $actor->id,
                        'form_key' => $formKey,
                        'ga_claim_id' => $context?->id,
                        'payload' => [],
                        'version' => 0,
                    ]);
                } else {
                    $locked = FormDraft::whereKey($draft->id)->lockForUpdate()->first();
                    if ($locked === null) {
                        throw new BusinessRuleException(__('ga.drafts.gone'));
                    }
                }

                $keep = self::parseKeptIds($keptIds)['d'];
                foreach ($locked->documents()->get() as $existing) {
                    if (! in_array((int) $existing->id, $keep, true)) {
                        $removedPaths[] = $existing->file_path;
                        $existing->delete();
                    }
                }

                foreach ($newFiles as [$field, $file]) {
                    $path = 'form-drafts/'.$locked->id.'/'.$file->hashName(); // biz-time:ignore storage path
                    $written[] = $path;
                    $stored = $this->files->storeUpload($file, self::PROFILES[$formKey], $path, $field);
                    $locked->documents()->create([
                        'field' => $field,
                        'file_path' => $stored['file_path'],
                        'original_filename' => $stored['file_name'],
                        'mime_type' => $stored['file_type'],
                        'file_size' => $stored['file_size'],
                        'file_inspection_id' => $stored['file_inspection_id'],
                        'uploaded_by' => $actor->id,
                    ]);
                }

                $this->assertFileLimits($formKey, $locked);

                $locked->update([
                    'payload' => $payload,
                    'summary' => $this->summary($formKey, $payload, $context),
                    'version' => (int) $locked->version + 1,
                ]);

                return $locked->fresh('documents');
            });
        } catch (Throwable $e) {
            foreach ($written as $path) {
                Storage::disk('private')->delete($path);
            }
            throw $e;
        }

        foreach ($removedPaths as $path) {
            Storage::disk('private')->delete($path);
        }

        return $saved;
    }

    public function discard(User $actor, FormDraft $draft): void
    {
        Gate::forUser($actor)->authorize('delete', $draft);

        $paths = DB::transaction(function () use ($draft): array {
            $locked = FormDraft::whereKey($draft->id)->lockForUpdate()->first();
            if ($locked === null) {
                return [];
            }
            $paths = $locked->documents()->pluck('file_path')->all();
            $locked->delete();

            return $paths;
        });

        foreach ($paths as $path) {
            Storage::disk('private')->delete($path);
        }
    }

    /**
     * Resolve a draft hash posted with a form; null when absent. Owner, form and
     * context must match (anything else is a 404 so ids cannot be probed).
     */
    public function resolveOwned(User $actor, mixed $hash, string $formKey, ?GaClaim $context = null): ?FormDraft
    {
        if (! is_string($hash) || $hash === '') {
            return null;
        }
        abort_if(ctype_digit($hash), 404);
        $draft = (new FormDraft)->resolveRouteBinding($hash);
        abort_unless($draft instanceof FormDraft && $draft->isOwnedBy($actor) && $draft->form_key === $formKey
            && (int) $draft->ga_claim_id === (int) $context?->id, 404);

        return $draft;
    }

    /**
     * Lock the draft inside the caller's transaction (lock order: employees, ga_claims,
     * settlements, then form_drafts). A second submit of the same draft finds no row.
     */
    public function lockForSubmit(FormDraft $draft): FormDraft
    {
        $locked = FormDraft::whereKey($draft->id)->with('documents')->lockForUpdate()->first();
        if ($locked === null) {
            throw new BusinessRuleException(__('ga.drafts.already_submitted'));
        }

        return $locked;
    }

    /**
     * Kept draft documents of one field, in upload order.
     *
     * @param  list<string>  $keptIds
     * @return Collection<int, FormDraftDocument>
     */
    public function keptDocuments(FormDraft $locked, array $keptIds, string $field): Collection
    {
        $keep = self::parseKeptIds($keptIds)['d'];

        return $locked->documents->filter(fn (FormDraftDocument $doc): bool => $doc->field === $field && in_array((int) $doc->id, $keep, true))->values();
    }

    /**
     * Check whether the actor owns the referenced draft and keeps at least one
     * stored document for the given field. Prevents forged kept_document_ids[]
     * from bypassing mandatory file upload rules in FormRequests.
     *
     * @param  array<int, mixed>  $keptIds
     */
    public function hasOwnedKeptDocument(?User $actor, mixed $draftHash, string $formKey, array $keptIds, string $field, ?GaClaim $context = null): bool
    {
        if (! $actor instanceof User || ! is_string($draftHash) || $draftHash === '' || ctype_digit($draftHash)) {
            return false;
        }

        $keep = self::parseKeptIds($keptIds)['d'];
        if ($keep === []) {
            return false;
        }

        $draft = (new FormDraft)->resolveRouteBinding($draftHash);
        if (! $draft instanceof FormDraft || ! $draft->isOwnedBy($actor) || $draft->form_key !== $formKey
            || (int) $draft->ga_claim_id !== (int) $context?->id) {
            return false;
        }

        return $draft->documents()
            ->where('field', $field)
            ->whereIn('id', $keep)
            ->exists();
    }

    /**
     * Delete the draft row after its kept files were attached to domain rows.
     * Returns the paths of files that were not promoted; delete them after commit.
     *
     * @param  list<int>  $promotedIds
     * @return list<string>
     */
    public function completeSubmit(FormDraft $locked, array $promotedIds): array
    {
        $orphans = $locked->documents
            ->reject(fn (FormDraftDocument $doc): bool => in_array((int) $doc->id, $promotedIds, true))
            ->pluck('file_path')->values()->all();
        $locked->delete();

        return $orphans;
    }

    /**
     * @param  list<string>  $paths
     */
    public function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            Storage::disk('private')->delete($path);
        }
    }

    /**
     * Split kept_document_ids[] into draft ("d:") and GA document ("g:") ids.
     *
     * @param  array<int, mixed>  $raw
     * @return array{d: list<int>, g: list<int>}
     */
    public static function parseKeptIds(array $raw): array
    {
        $out = ['d' => [], 'g' => []];
        foreach ($raw as $value) {
            if (is_string($value) && preg_match('/^([dg]):(\d{1,18})$/', $value, $m) === 1) {
                $out[$m[1]][] = (int) $m[2];
            }
        }

        return ['d' => array_values(array_unique($out['d'])), 'g' => array_values(array_unique($out['g']))];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function sanitize(string $formKey, array $input): array
    {
        $payload = [];
        foreach (self::SCALARS[$formKey] as $key) {
            $value = $this->scalar($input[$key] ?? null);
            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        $maxItems = (int) config('ga_claims.max_entertainment_items', 25);
        $maxRelations = (int) config('ga_claims.max_relations', 20);
        $rawItems = is_array($input['entertainment_items'] ?? null) ? array_values($input['entertainment_items']) : [];

        if ($rawItems === [] && (is_array($input['entertainment'] ?? null) || is_array($input['relations'] ?? null))) {
            $legacyEnt = is_array($input['entertainment'] ?? null) ? $input['entertainment'] : [];
            $legacyEnt['relations'] = is_array($input['relations'] ?? null) ? $input['relations'] : [];
            $rawItems = [$legacyEnt];
        }

        $items = [];
        foreach ($rawItems as $rawItem) {
            if (! is_array($rawItem) || count($items) >= $maxItems) {
                continue;
            }
            $cleanItem = [];
            foreach (self::ENTERTAINMENT_FIELDS as $key) {
                $value = $this->scalar($rawItem[$key] ?? null);
                if ($value !== null) {
                    $cleanItem[$key] = $value;
                }
            }
            $cleanRelations = [];
            foreach (array_values(is_array($rawItem['relations'] ?? null) ? $rawItem['relations'] : []) as $row) {
                if (! is_array($row) || count($cleanRelations) >= $maxRelations) {
                    continue;
                }
                $cleanRow = [];
                foreach (self::RELATION_FIELDS as $key) {
                    $cleanRow[$key] = $this->scalar($row[$key] ?? null) ?? '';
                }
                if (implode('', $cleanRow) !== '') {
                    $cleanRelations[] = $cleanRow;
                }
            }
            if ($cleanRelations !== []) {
                $cleanItem['relations'] = $cleanRelations;
            }
            $meaningful = array_diff_key($cleanItem, ['total_person' => true]);
            if ($meaningful !== []) {
                $items[] = $cleanItem;
            }
        }
        if ($items !== []) {
            $payload['entertainment_items'] = $items;
        }

        $maxUpdItems = (int) config('ga_claims.max_upd_items', 50);
        $rawUpdItems = is_array($input['upd_items'] ?? null) ? array_values($input['upd_items']) : [];
        $updItems = [];
        foreach ($rawUpdItems as $rawUpd) {
            if (! is_array($rawUpd) || count($updItems) >= $maxUpdItems) {
                continue;
            }
            $cleanUpd = [];
            foreach (self::UPD_FIELDS as $key) {
                $value = $this->scalar($rawUpd[$key] ?? null);
                if ($value !== null) {
                    $cleanUpd[$key] = $value;
                }
            }
            $meaningfulUpd = array_diff_key($cleanUpd, ['eligibility_code' => true]);
            if ($meaningfulUpd !== []) {
                $updItems[] = $cleanUpd;
            }
        }
        if ($updItems !== []) {
            $payload['upd_items'] = $updItems;
        }

        return $payload;
    }

    private function scalar(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 1000);
    }

    /**
     * @param  array<string, mixed>  $uploads
     * @return list<array{0: string, 1: UploadedFile}>
     */
    private function collectUploads(string $formKey, array $uploads): array
    {
        $out = [];
        foreach (array_keys(self::FILE_FIELDS[$formKey]) as $field) {
            foreach (array_values(array_filter((array) ($uploads[$field] ?? []), fn ($f) => $f instanceof UploadedFile)) as $file) {
                $out[] = [$field, $file];
            }
        }

        return $out;
    }

    private function assertFileLimits(string $formKey, FormDraft $draft): void
    {
        $counts = $draft->documents()->reorder()->selectRaw('field, count(*) as aggregate')->groupBy('field')->pluck('aggregate', 'field');
        foreach (self::FILE_FIELDS[$formKey] as $field => $configKey) {
            $max = (int) config('ga_claims.'.$configKey, 5);
            if ((int) ($counts[$field] ?? 0) > $max) {
                throw ValidationException::withMessages([$field => __('ga.drafts.too_many_files', ['max' => $max])]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function summary(string $formKey, array $payload, ?GaClaim $context): string
    {
        if ($formKey === FormDraft::FORM_GA_SETTLEMENT) {
            return mb_substr(__('ga.drafts.settlement_summary', ['number' => $context?->claim_number ?? '-']), 0, 200);
        }

        $type = $payload['claim_type'] ?? null;
        $label = $type !== null ? GaClaim::claimTypeLabel($type) : __('ga.drafts.untitled');
        if ($formKey === FormDraft::FORM_PAYMENT_VOUCHER && ($payload['payee_type'] ?? null) !== 'EMPLOYEE') {
            $label = $payload['payee_name'] ?? $payload['description'] ?? __('ga.drafts.untitled');
        }

        return mb_substr((string) $label, 0, 200);
    }
}
