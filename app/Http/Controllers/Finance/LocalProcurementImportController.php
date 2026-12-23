<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\LocalInvoice\RevalidateLocalProcurementImportRequest;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalProcurementImport;
use App\Models\LocalPurchaseOrder;
use App\Models\User;
use App\Services\LocalInvoice\LocalProcurementImportProgress;
use App\Services\LocalInvoice\LocalProcurementImportService;
use App\Services\RegionalDisplayFormatter;
use App\Support\SpreadsheetCellSanitizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LocalProcurementImportController extends Controller
{
    public function index(Request $request, RegionalDisplayFormatter $formatter, LocalProcurementImportService $service)
    {
        Gate::authorize('create', LocalProcurementImport::class);
        $request->validate(['active' => ['sometimes', 'boolean'], 'include_recoverable' => ['sometimes', 'boolean']]);
        $base = LocalProcurementImport::where('user_id', $request->user()->id)->whereIn('kind', LocalProcurementImport::KINDS)
            ->with('attachments.fileInspection');
        $columns = ['id', 'user_id', 'kind', 'status', 'original_filename', 'processed_rows', 'created_at', 'updated_at',
            'attempt', 'owner_job_key', 'summary', 'expires_at', 'cleaned_at', 'queued_at'];
        if ($request->boolean('active')) {
            $imports = (clone $base)->whereIn('status', LocalProcurementImport::ACTIVE)
                ->where(fn ($q) => $q->where('expires_at', '>', now())->orWhereIn('status', ['READING', 'VALIDATING', 'IMPORTING']))
                ->latest('id')->limit(100)->get($columns);
            if ($request->boolean('include_recoverable') && $imports->count() < 100) {
                $recoverable = (clone $base)->whereIn('status', ['VALIDATION_FAILED', 'FAILED'])
                    ->where('expires_at', '>', now())->whereNull('cleaned_at')->latest('id')->limit(100 - $imports->count())->get($columns);
                $imports = $imports->merge($recoverable)->sortByDesc('id')->values();
            }
        } else {
            $imports = $base->where(fn ($q) => $q->whereIn('status', LocalProcurementImport::ACTIVE)->orWhere('created_at', '>', now()->subDays(3)))
                ->latest('id')->limit(100)->get($columns);
        }

        return response()->json($imports->map(fn ($import) => ['id' => $import->hash, 'kind' => $import->kind,
            'status' => $import->status, 'filename' => $import->original_filename,
            'created_at' => $import->created_at ? $formatter->timestamp($import->created_at) : null,
            'processed_rows' => (int) $import->processed_rows,
            'summary' => Arr::only($import->summary ?? [], ['source_rows', 'new_po', 'new_gr', 'po_pr_filled', 'existing_po', 'existing_gr', 'invalid']),
            'validation_attempt' => (int) $import->attempt, 'can_revalidate' => $service->canRevalidate($import),
            'expires_at' => $import->expires_at->toIso8601String(),
            'revalidate_url' => route($this->prefix($request).'.imports.revalidate', $import),
            'progress' => $progress = app(LocalProcurementImportProgress::class)->read($import),
            'queue_position' => app(LocalProcurementImportProgress::class)->queuePosition($import, $import->status, $progress['phase']),
            'status_url' => route($this->prefix($request).'.imports.status', $import)]))->header('Cache-Control', 'private, no-store');
    }

    public function status(Request $request, LocalProcurementImport $procurementImport, LocalProcurementImportService $service)
    {
        Gate::authorize('view', $procurementImport);
        $request->validate(['progress_only' => ['sometimes', 'boolean']]);
        $status = $this->effectiveStatus($procurementImport);
        $progress = app(LocalProcurementImportProgress::class)->read($procurementImport, $status);
        if ($request->boolean('progress_only')) {
            return response()->json(['id' => $procurementImport->hash, 'kind' => $procurementImport->kind, 'status' => $status,
                'filename' => $procurementImport->original_filename, 'processed_rows' => (int) $procurementImport->processed_rows,
                'source_rows' => (int) $procurementImport->source_rows, 'failure' => $procurementImport->failure,
                'validation_attempt' => (int) $procurementImport->attempt,
                'queue_position' => app(LocalProcurementImportProgress::class)->queuePosition($procurementImport, $status, $progress['phase']),
                'progress' => $progress])->header('Cache-Control', 'private, no-store');
        }

        return response()->json($this->statusPayload($request, $procurementImport, $service))
            ->header('Cache-Control', 'private, no-store');
    }

    public function statusPayload(Request $request, LocalProcurementImport $procurementImport, LocalProcurementImportService $service): array
    {
        $status = $this->effectiveStatus($procurementImport);
        $supported = in_array($procurementImport->kind, LocalProcurementImport::KINDS, true);
        $progress = app(LocalProcurementImportProgress::class)->read($procurementImport, $status);
        $page = $this->page($procurementImport, false);
        $errors = $this->page($procurementImport, true);

        return ['id' => $procurementImport->hash, 'kind' => $procurementImport->kind, 'status' => $status,
            'filename' => $procurementImport->original_filename,
            'progress' => $progress,
            'queue_position' => app(LocalProcurementImportProgress::class)->queuePosition($procurementImport, $status, $progress['phase']),
            'previous_import' => in_array($status, ['READY', 'VALIDATION_FAILED'], true) ? $this->previousImport($request, $procurementImport) : null,
            'validation_attempt' => (int) $procurementImport->attempt,
            'can_revalidate' => $supported && $service->canRevalidate($procurementImport),
            'expires_at' => $procurementImport->expires_at->toIso8601String(),
            'revalidate_url' => $supported ? route($this->prefix($request).'.imports.revalidate', $procurementImport) : null,
            'status_url' => route($this->prefix($request).'.imports.status', $procurementImport),
            'results_url' => $status === 'COMPLETED' ? $this->resultsUrl($request, $procurementImport) : null,
            'processed_rows' => $procurementImport->processed_rows, 'source_rows' => $procurementImport->source_rows,
            'failure' => $procurementImport->failure, 'warnings' => array_slice($procurementImport->warnings ?? [], 0, 100),
            'warnings_total' => count($procurementImport->warnings ?? []),
            'token' => $supported && $status === 'READY' ? $service->tokenFor($procurementImport) : null,
            'confirm_url' => $supported ? route($this->prefix($request).'.import.'.strtolower($procurementImport->kind).'.confirm') : null,
            'preview' => ['success' => $supported && $status === 'READY', 'summary' => $procurementImport->summary ?? [],
                'rows' => $page['data'], 'errors' => $errors['data'], 'source_row_count' => $procurementImport->source_rows],
            'records_url' => route($this->prefix($request).'.imports.records', $procurementImport),
            'records_total' => $page['total'], 'errors_total' => $errors['total'],
            'errors_url' => route($this->prefix($request).'.imports.errors', $procurementImport)];
    }

    /**
     * The same file (same SHA-256 and kind) was already saved earlier. Only a warning: a file
     * is sometimes uploaded again on purpose, and its registered documents are skipped anyway.
     */
    private function previousImport(Request $request, LocalProcurementImport $import): ?array
    {
        $previous = LocalProcurementImport::where('kind', $import->kind)->where('checksum', $import->checksum)
            ->where('status', 'COMPLETED')->where('id', '!=', $import->id)->latest('finished_at')->first(['id', 'user_id', 'finished_at']);

        return $previous ? ['finished_at' => $previous->finished_at ? app(RegionalDisplayFormatter::class)->timestamp($previous->finished_at) : null,
            'by_you' => (int) $previous->user_id === (int) $request->user()->id] : null;
    }

    private function effectiveStatus(LocalProcurementImport $procurementImport): string
    {
        return in_array($procurementImport->status, ['QUEUED', 'READY', 'VALIDATION_FAILED', 'FAILED'], true) && $procurementImport->expires_at->isPast()
            ? 'EXPIRED' : $procurementImport->status;
    }

    public function records(Request $request, LocalProcurementImport $procurementImport)
    {
        Gate::authorize('view', $procurementImport);

        return response()->json($this->page($procurementImport, false))->header('Cache-Control', 'private, no-store');
    }

    public function errors(Request $request, LocalProcurementImport $procurementImport)
    {
        Gate::authorize('view', $procurementImport);

        if ($request->boolean('summary')) {
            return response()->json(['groups' => $this->errorSummary($procurementImport)])->header('Cache-Control', 'private, no-store');
        }

        return response()->json($this->page($procurementImport, true))->header('Cache-Control', 'private, no-store');
    }

    /** Seluruh error validasi (semua halaman) sebagai CSV untuk diperbaiki di spreadsheet. */
    public function downloadErrors(Request $request, LocalProcurementImport $procurementImport): StreamedResponse
    {
        Gate::authorize('view', $procurementImport);
        $base = pathinfo((string) $procurementImport->original_filename, PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $base), '-.') ?: 'import';
        $filename = mb_substr($base, 0, 80).'-errors.csv';
        $source = $this->errorSource($procurementImport);
        $headings = [__('local_procurement.import.row'), __('local_procurement.large_import.error_column'),
            __('local_procurement.large_import.error_code'), __('local_procurement.large_import.error_message'), 'PO', 'GR',
            // Added at the end, so sheets built on the first six columns keep working.
            __('local_procurement.large_import.error_value'), __('local_procurement.large_import.error_fix')];

        return response()->streamDownload(function () use ($source, $headings) {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headings);
            foreach (DB::query()->fromSub($source, 'import_errors')->orderBy('source_row')->cursor() as $row) {
                $values = json_decode((string) ($row->values ?? ''), true) ?: [];
                foreach (json_decode($row->errors, true) ?: [] as $error) {
                    $context = is_array($error['context'] ?? null) ? $error['context'] : [];
                    $value = is_string($error['column'] ?? null) ? ($values[$error['column']] ?? null) : null;
                    fputcsv($out, [
                        (string) ($error['row'] ?? $row->source_row),
                        SpreadsheetCellSanitizer::text($this->columnLabel($error['column'] ?? null), ''),
                        SpreadsheetCellSanitizer::text($error['code'] ?? 'ROW_INVALID', ''),
                        SpreadsheetCellSanitizer::text($error['message'] ?? '', ''),
                        SpreadsheetCellSanitizer::text($context['po_number'] ?? '', ''),
                        SpreadsheetCellSanitizer::text($context['gr_number'] ?? '', ''),
                        SpreadsheetCellSanitizer::text(is_scalar($value) ? mb_substr((string) $value, 0, 500) : '', ''),
                        SpreadsheetCellSanitizer::text($this->fixHint($error['code'] ?? 'ROW_INVALID'), ''),
                    ]);
                }
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function cancel(Request $request, LocalProcurementImport $procurementImport)
    {
        Gate::authorize('confirm', $procurementImport);
        DB::transaction(function () use ($request, $procurementImport) {
            $actor = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $import = LocalProcurementImport::whereKey($procurementImport->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('confirm', $import);
            abort_if(in_array($import->status, ['IMPORTING', 'COMPLETED'], true), 409, __('local_procurement.large_import.not_ready'));
            $import->update(['status' => 'CANCELLED', 'finished_at' => now(), 'lease_expires_at' => null]);
        });

        return response()->json(['status' => 'CANCELLED']);
    }

    public function revalidate(RevalidateLocalProcurementImportRequest $request, LocalProcurementImport $procurementImport, LocalProcurementImportService $service)
    {
        $import = $service->revalidate($request->user(), $procurementImport, (int) $request->validated('expected_attempt'));

        if (in_array($import->status, LocalProcurementImport::TERMINAL, true)) {
            return response()->json($this->statusPayload($request, $import, $service), 200)
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['id' => $import->hash, 'status' => $import->status,
            'validation_attempt' => (int) $import->attempt, 'status_url' => route($this->prefix($request).'.imports.status', $import)], 202)
            ->header('Cache-Control', 'private, no-store');
    }

    private function page(LocalProcurementImport $import, bool $errors): array
    {
        $request = request();
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $base = DB::table('local_procurement_import_records')->where('import_id', $import->id)->where('attempt', $import->attempt);
        $filter = null;
        if ($errors) {
            $request->validate(['code' => ['nullable', 'string', 'regex:/^[A-Z_]{1,40}$/'], 'column' => ['nullable', 'string', 'regex:/^[a-z_]{1,40}$/']]);
            $query = DB::query()->fromSub($this->errorSource($import), 'import_errors');
            if ($request->filled('code') && $request->filled('column')) {
                $filter = [(string) $request->query('code'), (string) $request->query('column')];
                // Hanya baris yang memuat error dengan kode + kolom terpilih (JSON_TABLE: MySQL 8 & MariaDB 10.6+).
                $query = DB::query()->fromSub($this->errorSource($import), 'import_errors')
                    ->join(DB::raw(self::ERROR_ENTRIES), DB::raw('1'), '=', DB::raw('1'))
                    ->whereRaw("COALESCE(error_entries.error_code, 'ROW_INVALID') = ?", [$filter[0]])
                    ->whereRaw("COALESCE(error_entries.error_column, 'other') = ?", [$filter[1]])
                    ->distinct()->select(['import_errors.source_row', 'import_errors.errors']);
                // Bungkus agar hitungan paginator memakai baris DISTINCT, bukan baris hasil join.
                $query = DB::query()->fromSub($query, 'filtered_errors');
            }
        } else {
            $query = $base->select(['source_row', 'source_count', 'kind', 'values']);
        }
        $page = $query->orderBy('source_row')->paginate((int) config('local_procurement_imports.page_size'));
        $data = $page->getCollection()->map(function ($row) use ($errors) {
            if ($errors) {
                return json_decode($row->errors, true);
            }
            $values = json_decode($row->values, true);
            $action = $values['action'] ?? 'NEW';
            $label = match ($action) {
                'NEW' => __('finance.async_copy.'.($row->kind === 'PO' ? 'new_po' : 'new_gr')),
                'FILL_PR' => __('local_procurement.pr_import.fill_action'),
                'EXISTING' => __('finance.async_copy.existing'), 'CONFLICT' => __('finance.async_copy.conflict'),
                'UNMATCHED_PO' => __('finance.async_copy.unmatched'), 'PO_CLOSED' => __('finance.async_copy.closed'),
                default => __('finance.async_copy.unknown'),
            };

            return array_merge($values, ['source_rows_count' => $row->source_count, 'kind' => $row->kind, 'action_label' => $label]);
        })->all();
        if ($errors) {
            $data = array_merge([], ...$data);
            if ($filter !== null) {
                $data = array_values(array_filter($data, fn ($error) => ($error['code'] ?? 'ROW_INVALID') === $filter[0]
                    && ($error['column'] ?? 'other') === $filter[1]));
            }
            $data = $this->errorActions($request, $data);
        }

        return ['data' => $data, 'total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()];
    }

    private const ERROR_ENTRIES = "JSON_TABLE(import_errors.errors, '$[*]' COLUMNS(error_code VARCHAR(64) PATH '$.code', error_column VARCHAR(64) PATH '$.column')) AS error_entries";

    /** Baris (record + row sumber) yang memuat error pada attempt aktif. */
    private function errorSource(LocalProcurementImport $import): Builder
    {
        $rows = DB::table('local_procurement_import_rows')->where('import_id', $import->id)->where('attempt', $import->attempt)
            ->whereRaw('JSON_LENGTH(errors) > 0')->select(['source_row', 'errors', 'values']);

        return DB::table('local_procurement_import_records')->where('import_id', $import->id)->where('attempt', $import->attempt)
            ->whereRaw('JSON_LENGTH(errors) > 0')->select(['source_row', 'errors', 'values'])->unionAll($rows);
    }

    /** Jumlah error per kode + kolom, dihitung di database atas seluruh attempt (bukan halaman tampil). */
    private function errorSummary(LocalProcurementImport $import): array
    {
        return DB::query()->fromSub($this->errorSource($import), 'import_errors')
            ->join(DB::raw(self::ERROR_ENTRIES), DB::raw('1'), '=', DB::raw('1'))
            ->selectRaw("COALESCE(error_entries.error_code, 'ROW_INVALID') AS code, COALESCE(error_entries.error_column, 'other') AS error_column, COUNT(*) AS errors, COUNT(DISTINCT import_errors.source_row) AS source_rows")
            ->groupByRaw("COALESCE(error_entries.error_code, 'ROW_INVALID'), COALESCE(error_entries.error_column, 'other')")
            ->orderByDesc('errors')->limit(50)->get()
            ->map(fn ($group) => ['code' => (string) $group->code, 'column' => (string) $group->error_column,
                'errors' => (int) $group->errors, 'rows' => (int) $group->source_rows])->all();
    }

    private function fixHint(mixed $code): string
    {
        // The same hints the import modal shows next to each error.
        $key = 'js.local_import.fix_'.(is_string($code) && preg_match('/^[A-Z_]{1,40}$/', $code) ? $code : 'ROW_INVALID');
        $hint = __($key);

        return $hint === $key ? __('js.local_import.fix_ROW_INVALID') : $hint;
    }

    private function columnLabel(mixed $column): string
    {
        $key = is_string($column) && preg_match('/^[a-z_]{1,40}$/', $column) ? $column : 'other';
        $label = __('js.local_import.column.'.$key);

        return $label === 'js.local_import.column.'.$key ? __('js.local_import.column.other') : $label;
    }

    private function errorActions(Request $request, array $errors): array
    {
        $references = collect($errors)->pluck('context');
        $poNumbers = $references->pluck('po_number')->filter(fn ($number) => is_string($number) && mb_strlen($number) <= 100)->unique()->values();
        $grNumbers = $references->pluck('gr_number')->filter(fn ($number) => is_string($number) && mb_strlen($number) <= 100)->unique()->values();
        $pos = $poNumbers->isEmpty() ? collect() : LocalPurchaseOrder::whereIn('po_number', $poNumbers)->get(['id', 'po_number'])->keyBy(fn ($po) => mb_strtolower($po->po_number));
        $grs = $grNumbers->isEmpty() ? collect() : LocalGoodsReceipt::whereIn('gr_number', $grNumbers)->get(['id', 'gr_number', 'local_purchase_order_id'])->keyBy(fn ($gr) => mb_strtolower($gr->gr_number));
        $parentIds = $grs->pluck('local_purchase_order_id')->unique()->values();
        $parents = $parentIds->isEmpty() ? collect() : LocalPurchaseOrder::whereIn('id', $parentIds)->get(['id'])->keyBy('id');
        $prefix = $this->prefix($request);

        return array_map(function ($error) use ($pos, $grs, $parents, $prefix) {
            $code = $error['code'] ?? 'ROW_INVALID';
            $context = $error['context'] ?? [];
            $po = $pos->get(mb_strtolower((string) ($context['po_number'] ?? '')));
            $gr = $grs->get(mb_strtolower((string) ($context['gr_number'] ?? '')));
            $action = null;
            if ($code === 'GR_CANCELLED' || ($code === 'IDENTITY_CONFLICT' && $gr)) {
                if ($gr && ($parent = $parents->get($gr->local_purchase_order_id))) {
                    $action = ['url' => route($prefix.'.show', $parent), 'label' => __('local_procurement.large_import.open_document')];
                }
            } elseif (in_array($code, ['PO_NOT_FOUND', 'PO_CANCELLED', 'PO_CLOSED', 'IDENTITY_CONFLICT', 'PR_CONFLICT'], true) && ! empty($context['po_number'])) {
                $action = ['url' => $po ? route($prefix.'.show', $po) : route($prefix.'.index', ['q' => $context['po_number']]),
                    'label' => __($po ? 'local_procurement.large_import.open_document' : 'local_procurement.large_import.open_po')];
            }

            return array_merge($error, ['code' => $code, 'action' => $action]);
        }, $errors);
    }

    private function resultsUrl(Request $request, LocalProcurementImport $import): string
    {
        $prefix = $this->prefix($request);
        if ($import->kind === 'GR') {
            $poKeys = [];
            DB::table('local_procurement_import_records')
                ->where('import_id', $import->id)
                ->where('attempt', $import->attempt)
                ->where('kind', 'GR')
                ->select(['id', 'values'])
                ->chunkById(500, function ($rows) use (&$poKeys) {
                    foreach ($rows as $row) {
                        $values = json_decode($row->values, true);
                        $poKey = mb_strtolower(trim((string) ($values['po_key'] ?? $values['po_number'] ?? '')));
                        if ($poKey === '') {
                            continue;
                        }
                        $poKeys[$poKey] = true;
                        if (count($poKeys) > 1) {
                            return false;
                        }
                    }

                    return true;
                });
            if (count($poKeys) === 1 && ($po = LocalPurchaseOrder::where('po_number', array_key_first($poKeys))->first(['id']))) {
                return route($prefix.'.show', $po);
            }
        }

        return route($prefix.'.index');
    }

    private function prefix(Request $request): string
    {
        return str_starts_with($request->route()->getName(), 'purchasing.') ? 'purchasing.local-procurement' : 'finance.local-procurement';
    }
}
