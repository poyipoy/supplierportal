<?php

namespace App\Http\Controllers\Purchasing;

use App\Exports\HistoricalBenchmarkTemplateExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReferencePrice\SaveMaterialReferencePriceRequest;
use App\Http\Requests\ReferencePrice\SupersedeMaterialReferencePriceRequest;
use App\Http\Requests\ReferencePrice\VoidMaterialReferencePriceRequest;
use App\Models\ExchangeRate;
use App\Models\HistoricalBenchmarkLine;
use App\Models\MasterDataAuditLog;
use App\Models\MaterialMaster;
use App\Models\MaterialReferencePrice;
use App\Models\PrItem;
use App\Models\ReferencePriceImport;
use App\Models\ReferencePriceRule;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\Pricing\HistoricalBenchmarkImportService;
use App\Services\Pricing\HistoricalReferencePriceService;
use App\Services\Pricing\MaterialReferencePriceService;
use App\Services\Pricing\ReferencePriceRuleImportService;
use App\Services\Pricing\ReferencePriceRuleResolver;
use App\Support\Grid\GridResponse;
use App\Support\Grid\ReferencePriceGridBuilder;
use App\Support\Procurement\ProcurementFeatures;
use App\Support\Security\InlinePreviewResponse;
use App\Support\ServerTabsResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MaterialReferencePriceController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware(static function (Request $request, \Closure $next) {
                abort_unless(
                    ProcurementFeatures::legacyReferencePriceWritesEnabled(),
                    403,
                    __('materials.reference_prices.legacy.read_only_error'),
                );

                return $next($request);
            }, only: ['store', 'supersede', 'void', 'notes']),
        ];
    }

    public function __construct(
        private readonly MaterialReferencePriceService $prices,
        private readonly ReferencePriceRuleImportService $ruleImportService,
        private readonly HistoricalBenchmarkImportService $benchmarkImportService
    ) {}

    public function index(Request $request, ReferencePriceGridBuilder $gridBuilder): View|JsonResponse
    {
        Gate::authorize('viewAny', MaterialReferencePrice::class);

        $prefix = $this->resolveIndexRoutePrefix($request);

        // Legacy Archive & Historical Benchmark filters
        $filters = $request->validate([
            'tab' => ['nullable', 'string', Rule::in(['rules', 'benchmark', 'historical', 'legacy'])],
            'search' => ['nullable', 'string', 'max:100'],
            'shape' => ['nullable', Rule::in([PrItem::SHAPE_FLAT, PrItem::SHAPE_ROUND, PrItem::SHAPE_HOLLOW])],
            'currency' => ['nullable', Rule::in(ExchangeRate::CURRENCIES)],
            'status' => ['nullable', Rule::in(['active', 'void', 'all'])],
            'po_status' => ['nullable', Rule::in(['completed', 'active', 'waiting_qc', 'overdue', 'all'])],
            'source' => ['nullable', Rule::in(['all', 'portal_po', 'imported'])],
            'history_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $activeTab = ReferencePriceGridBuilder::normalizeTab($filters['tab'] ?? 'rules');
        $status = $filters['status'] ?? MaterialReferencePrice::STATUS_ACTIVE;
        $poStatusFilter = $filters['po_status'] ?? 'completed';
        $sourceFilter = $filters['source'] ?? 'all';
        $targetCurrency = $filters['currency'] ?? ExchangeRate::CURRENCY_IDR;

        $benchmarkPreview = null;
        $benchmarkImportId = null;
        $benchmarkImportFilename = null;
        $sessionBenchmarkImportId = session('benchmark_import_id');
        if ($sessionBenchmarkImportId !== null) {
            $pendingBenchmarkImport = ReferencePriceImport::query()
                ->whereKey((int) $sessionBenchmarkImportId)
                ->where('import_type', ReferencePriceImport::TYPE_HISTORICAL_BENCHMARK)
                ->where('uploaded_by', $request->user()->id)
                ->where('status', ReferencePriceImport::STATUS_PREVIEWED)
                ->first();

            if ($pendingBenchmarkImport instanceof ReferencePriceImport) {
                $benchmarkPreview = $pendingBenchmarkImport->preview_diff;
                $benchmarkImportId = $pendingBenchmarkImport->id;
                $benchmarkImportFilename = $pendingBenchmarkImport->source_file_name;
            } else {
                session()->forget('benchmark_import_id');
            }
        }

        $rulesSsr = $activeTab === 'rules' ? $gridBuilder->rulesSsr($request, $prefix) : [];
        $benchmarkSsr = $activeTab === 'benchmark' ? $gridBuilder->benchmarkSsr($request, $prefix, $targetCurrency) : [];
        $legacySsr = $activeTab === 'legacy' ? $gridBuilder->legacySsr($request, $prefix) : [];

        $historicalLines = $benchmarkSsr['historicalLines'] ?? new LengthAwarePaginator([], 0, 25, 1, ['path' => $request->url()]);
        $legacyPrices = $legacySsr['legacyPrices'] ?? new LengthAwarePaginator([], 0, 25, 1, ['path' => $request->url()]);

        $materialOptions = ServerTabsResponse::wants($request)
            ? []
            : MaterialMaster::query()
                ->where('is_active', true)
                ->orderBy('material_code')
                ->get(['normalized_code', 'material_code', 'raw_category'])
                ->map(fn (MaterialMaster $material) => [
                    'value' => $material->normalized_code,
                    'label' => $material->material_code,
                    'sublabel' => $material->raw_category,
                ])
                ->all();

        $viewData = array_merge($rulesSsr, $benchmarkSsr, $legacySsr, [
            'activeTab' => $activeTab,
            'prices' => $legacyPrices,
            'legacyPrices' => $legacyPrices,
            'historicalLines' => $historicalLines,
            'poStatusFilter' => $poStatusFilter,
            'sourceFilter' => $sourceFilter,
            'targetCurrency' => $targetCurrency,
            'filters' => [...$filters, 'status' => $status, 'po_status' => $poStatusFilter, 'source' => $sourceFilter],
            'shapes' => [PrItem::SHAPE_FLAT, PrItem::SHAPE_ROUND, PrItem::SHAPE_HOLLOW],
            'currencies' => ExchangeRate::CURRENCIES,
            'materialOptions' => $materialOptions,
            'prefix' => $prefix,
            'rp' => 'materials.reference_prices',
            'preview' => session('import_preview'),
            'importId' => session('import_id'),
            'importFilename' => session('import_filename'),
            'benchmarkPreview' => $benchmarkPreview,
            'benchmarkImportId' => $benchmarkImportId,
            'benchmarkImportFilename' => $benchmarkImportFilename,
        ]);

        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('purchasing.reference-prices._content', $viewData)->render(),
                $activeTab,
                $request,
                ['nav' => view('purchasing.reference-prices._tabs', $viewData)->render()]
            )->header('Cache-Control', 'private, no-store');
        }

        return view('purchasing.reference-prices.index', $viewData);
    }

    public function gridData(Request $request, ReferencePriceGridBuilder $gridBuilder): GridResponse
    {
        Gate::authorize('viewAny', MaterialReferencePrice::class);

        $request->validate([
            'tab' => ['nullable', 'string', Rule::in(['rules', 'benchmark', 'historical', 'legacy'])],
        ]);

        return $gridBuilder->gridResponse($request, $this->resolveIndexRoutePrefix($request));
    }

    public function importPreview(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', ReferencePriceRule::class);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,bin', 'max:10240'],
            'import_mode' => ['required', Rule::in([ReferencePriceImport::MODE_REPLACE, ReferencePriceImport::MODE_MERGE])],
            'sheet_name' => ['nullable', 'string', 'max:50'],
        ]);

        $file = $request->file('file');
        $sheetName = $validated['sheet_name'] ?? 'Kategori';
        $mode = $validated['import_mode'];

        app(FileInspectionService::class)->inspectUpload($file, 'spreadsheet_import', 'file');

        $sourcePath = $file->getPathname();
        if ($sourcePath === '' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
            $sourcePath = $file->getRealPath() ?: '';
        }

        if ($sourcePath === '' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
            $msg = __('materials.reference_prices.rules.file_unreadable');

            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg], 422)
                : back()->with('error', $msg);
        }

        $relativeDir = 'private/reference_price_imports';
        Storage::makeDirectory($relativeDir);
        $fileName = $file->hashName();
        $path = $relativeDir.'/'.$fileName;
        $fullPath = Storage::path($path);

        if (! copy($sourcePath, $fullPath)) {
            $msg = __('materials.reference_prices.rules.file_store_failed');

            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg], 500)
                : back()->with('error', $msg);
        }

        $fileHash = hash_file('sha256', $fullPath);

        try {
            $parsed = $this->ruleImportService->parseWorkbook($fullPath, $sheetName);
        } catch (\InvalidArgumentException $e) {
            Storage::delete($path);

            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Storage::delete($path);
            report($e);
            $msg = __('purchasing.copy.the_spreadsheet_could_not_be_read_verify_the_file_and_try_again');

            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        $preview = $this->ruleImportService->buildPreview($parsed, $mode);

        $safeSourceFilename = InlinePreviewResponse::safeFilename($file->getClientOriginalName());

        $import = ReferencePriceImport::create([
            'import_type' => ReferencePriceImport::TYPE_RULES,
            'uploaded_by' => $request->user()->id,
            'source_file_name' => $safeSourceFilename,
            'private_storage_path' => $path,
            'source_file_hash' => $fileHash,
            'source_sheet' => $sheetName,
            'import_mode' => $mode,
            'status' => ReferencePriceImport::STATUS_PREVIEWED,
            'parsed_count' => count($parsed),
            'preview_diff' => $preview,
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'import_id' => $import->id,
                'preview' => $preview,
            ]);
        }

        return back()->with([
            'import_preview' => $preview,
            'import_id' => $import->id,
            'import_filename' => $safeSourceFilename,
        ]);
    }

    public function importConfirm(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', ReferencePriceRule::class);

        $validated = $request->validate([
            'import_id' => ['required', 'integer', 'exists:reference_price_imports,id'],
        ]);

        $import = ReferencePriceImport::findOrFail((int) $validated['import_id']);

        if (
            $import->import_type !== ReferencePriceImport::TYPE_RULES
            || (int) $import->uploaded_by !== (int) $request->user()->id
            || $import->status !== ReferencePriceImport::STATUS_PREVIEWED
        ) {
            $msg = __('materials.reference_prices.rules.import_expired');
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        $previewDiff = $import->preview_diff;
        if (empty($previewDiff['valid']) || empty($previewDiff['candidate_rules'])) {
            $msg = __('materials.reference_prices.rules.import_conflicts');
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return back()->with('error', $msg);
        }

        $committed = false;
        try {
            $this->ruleImportService->commit($import, $previewDiff['candidate_rules'], $request->user());
            $committed = true;
        } finally {
            if ($committed && filled($import->private_storage_path)) {
                Storage::delete((string) $import->private_storage_path);
            }
        }

        $msg = __('materials.reference_prices.rules.import_success');
        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $msg,
            ]);
        }

        return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'rules'])
            ->with('success', $msg);
    }

    public function downloadBenchmarkTemplate(Request $request): BinaryFileResponse
    {
        Gate::authorize('create', HistoricalBenchmarkLine::class);

        return Excel::download(
            new HistoricalBenchmarkTemplateExport,
            'historical-benchmark-reference-prices-template.xlsx'
        );
    }

    public function benchmarkImportPreview(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', HistoricalBenchmarkLine::class);

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:10240'],
            'import_mode' => ['required', Rule::in([ReferencePriceImport::MODE_MERGE, ReferencePriceImport::MODE_REPLACE])],
            'sheet_name' => ['nullable', 'string', 'max:50'],
        ]);

        $file = $request->file('file');
        $clientExtension = strtolower(trim((string) $file->getClientOriginalExtension()));
        if (! in_array($clientExtension, ['xlsx', 'csv'], true)) {
            throw ValidationException::withMessages([
                'file' => [__('materials.reference_prices.historical_import.unsupported_extension')],
            ]);
        }

        app(FileInspectionService::class)->inspectUpload($file, 'spreadsheet_import', 'file');

        $sourcePath = $file->getPathname();
        if ($sourcePath === '' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
            $sourcePath = $file->getRealPath() ?: '';
        }

        if ($sourcePath === '' || ! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw ValidationException::withMessages([
                'file' => [__('materials.reference_prices.historical_import.file_unreadable')],
            ]);
        }

        $relativeDir = 'private/reference_price_imports';
        Storage::makeDirectory($relativeDir);
        $fileName = $file->hashName();
        $path = $relativeDir.'/'.$fileName;
        $fullPath = Storage::path($path);

        if (! copy($sourcePath, $fullPath)) {
            throw ValidationException::withMessages([
                'file' => [__('materials.reference_prices.historical_import.file_unreadable')],
            ]);
        }

        $fileHash = hash_file('sha256', $fullPath);
        if (! is_string($fileHash) || $fileHash === '') {
            Storage::delete($path);
            throw ValidationException::withMessages([
                'file' => [__('materials.reference_prices.historical_import.file_unreadable')],
            ]);
        }

        $sheetName = isset($validated['sheet_name']) && trim((string) $validated['sheet_name']) !== ''
            ? trim((string) $validated['sheet_name'])
            : null;
        $mode = $validated['import_mode'];

        try {
            $analysis = $this->benchmarkImportService->analyzeFile($fullPath, $mode, $sheetName, $clientExtension);
        } catch (\InvalidArgumentException $e) {
            Storage::delete($path);
            throw ValidationException::withMessages([
                'file' => [$e->getMessage()],
            ]);
        } catch (QueryException|\Error $e) {
            Storage::delete($path);
            throw $e;
        } catch (\Throwable $e) {
            Storage::delete($path);
            report($e);
            throw ValidationException::withMessages([
                'file' => [__('purchasing.copy.the_spreadsheet_could_not_be_read_verify_the_file_and_try_again')],
            ]);
        }

        $stalePathsToDelete = [];
        try {
            $import = DB::transaction(function () use ($request, $file, $path, $fileHash, $analysis, $mode, &$stalePathsToDelete): ReferencePriceImport {
                $staleImports = ReferencePriceImport::query()
                    ->where('import_type', ReferencePriceImport::TYPE_HISTORICAL_BENCHMARK)
                    ->where('uploaded_by', $request->user()->id)
                    ->where('status', ReferencePriceImport::STATUS_PREVIEWED)
                    ->lockForUpdate()
                    ->get();

                foreach ($staleImports as $stale) {
                    if (is_string($stale->private_storage_path) && $stale->private_storage_path !== '') {
                        $stalePathsToDelete[] = $stale->private_storage_path;
                    }
                    $stale->update(['status' => ReferencePriceImport::STATUS_REJECTED]);
                }

                return ReferencePriceImport::create([
                    'import_type' => ReferencePriceImport::TYPE_HISTORICAL_BENCHMARK,
                    'uploaded_by' => $request->user()->id,
                    'source_file_name' => mb_substr((string) $file->getClientOriginalName(), 0, 250),
                    'private_storage_path' => $path,
                    'source_file_hash' => $fileHash,
                    'source_sheet' => (string) ($analysis['preview']['sheet_name'] ?? ''),
                    'import_mode' => $mode,
                    'status' => ReferencePriceImport::STATUS_PREVIEWED,
                    'parsed_count' => $analysis['parsed_count'],
                    'preview_diff' => $analysis['preview'],
                ]);
            });
        } catch (\Throwable $e) {
            Storage::delete($path);
            throw $e;
        }

        foreach ($stalePathsToDelete as $stalePath) {
            try {
                Storage::delete($stalePath);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        session()->put('benchmark_import_id', $import->id);

        $redirectUrl = route($this->resolveIndexRouteName($request), ['tab' => 'benchmark']);

        if ($request->expectsJson()) {
            return response()->json([
                'redirect' => $redirectUrl,
                'success' => true,
                'import_id' => $import->id,
                'preview' => $analysis['preview'],
            ]);
        }

        return redirect()->to($redirectUrl);
    }

    public function benchmarkImportConfirm(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', HistoricalBenchmarkLine::class);

        $validated = $request->validate([
            'import_id' => ['required', 'integer', 'exists:reference_price_imports,id'],
        ]);

        $import = ReferencePriceImport::findOrFail((int) $validated['import_id']);

        try {
            $counts = $this->benchmarkImportService->commit($import, $request->user());
        } catch (\InvalidArgumentException $e) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'benchmark'])
                ->with('error', $e->getMessage());
        }

        session()->forget('benchmark_import_id');

        $totalApplied = (int) ($counts['new'] ?? 0) + (int) ($counts['updated'] ?? 0) + (int) ($counts['unchanged'] ?? 0);
        $msg = __('materials.reference_prices.historical_import.import_success', [
            'count' => $totalApplied,
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $msg,
                'counts' => $counts,
            ]);
        }

        return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'benchmark'])
            ->with('success', $msg);
    }

    public function benchmarkImportCancel(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', HistoricalBenchmarkLine::class);

        $validated = $request->validate([
            'import_id' => ['nullable', 'integer'],
        ]);

        $targetId = $validated['import_id'] ?? session('benchmark_import_id');
        $pathToDelete = null;
        if ($targetId !== null) {
            DB::transaction(function () use ($request, $targetId, &$pathToDelete): void {
                $pending = ReferencePriceImport::query()
                    ->whereKey((int) $targetId)
                    ->where('import_type', ReferencePriceImport::TYPE_HISTORICAL_BENCHMARK)
                    ->where('uploaded_by', $request->user()->id)
                    ->where('status', ReferencePriceImport::STATUS_PREVIEWED)
                    ->lockForUpdate()
                    ->first();

                if ($pending instanceof ReferencePriceImport) {
                    if (is_string($pending->private_storage_path) && $pending->private_storage_path !== '') {
                        $pathToDelete = $pending->private_storage_path;
                    }
                    $pending->update(['status' => ReferencePriceImport::STATUS_REJECTED]);
                }
            });
        }

        if ($pathToDelete !== null) {
            try {
                Storage::delete($pathToDelete);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        session()->forget('benchmark_import_id');

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'benchmark']);
    }

    public function destroyBenchmarkLine(Request $request, HistoricalBenchmarkLine $benchmarkLine): JsonResponse|RedirectResponse
    {
        Gate::authorize('delete', $benchmarkLine);

        Cache::lock(HistoricalBenchmarkImportService::MUTATION_LOCK_KEY, 30)->block(10, function () use ($request, $benchmarkLine): void {
            DB::transaction(function () use ($request, $benchmarkLine): void {
                $locked = HistoricalBenchmarkLine::query()
                    ->whereKey($benchmarkLine->id)
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof HistoricalBenchmarkLine) {
                    abort(404);
                }

                $before = $locked->getAttributes();
                $locked->delete();

                MasterDataAuditLog::record($locked, MasterDataAuditLog::DELETED, $before, null, $request->user());
            });
        });

        $this->benchmarkImportService->resetBenchmarkCaches();

        $message = __('materials.reference_prices.historical_import.deleted_success');

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'benchmark'])
            ->with('success', $message);
    }

    public function saveCategory(Request $request): RedirectResponse
    {
        Gate::authorize('create', ReferencePriceRule::class);

        $validated = $request->validate([
            'category_key' => ['required', 'string', 'max:50'],
            'category_name' => ['required', 'string', 'max:100'],
            'dimension_min' => ['required', 'integer', 'min:1'],
            'dimension_max' => ['required', 'integer', 'min:1', 'gte:dimension_min'],
            'form_mode' => ['nullable', Rule::in(['create', 'edit'])],
            'rule_id' => ['nullable', 'integer', 'exists:reference_price_rules,id'],
        ]);

        $formMode = $validated['form_mode'] ?? null;
        $ruleId = isset($validated['rule_id']) ? (int) $validated['rule_id'] : null;
        $categoryKey = trim((string) $validated['category_key']);
        $categoryName = trim((string) $validated['category_name']);
        $dimMin = (int) $validated['dimension_min'];
        $dimMax = (int) $validated['dimension_max'];

        $errorMessage = DB::transaction(function () use ($request, $formMode, $ruleId, $categoryKey, $categoryName, $dimMin, $dimMax): ?string {
            $lockedRules = ReferencePriceRule::query()
                ->orderBy('dimension_min')
                ->lockForUpdate()
                ->get();

            $targetRule = null;
            if ($ruleId !== null) {
                $targetRule = $lockedRules->firstWhere('id', $ruleId);
                if (! $targetRule instanceof ReferencePriceRule) {
                    abort(404);
                }
                Gate::authorize('update', $targetRule);

                $duplicate = $lockedRules->first(
                    fn (ReferencePriceRule $r): bool => $r->id !== $targetRule->id
                        && mb_strtolower($r->category_key) === mb_strtolower($categoryKey)
                );
                if ($duplicate instanceof ReferencePriceRule) {
                    return __('materials.reference_prices.rules.duplicate_key', ['key' => $categoryKey]);
                }
            } elseif ($formMode === 'create') {
                $duplicate = $lockedRules->first(
                    fn (ReferencePriceRule $r): bool => mb_strtolower($r->category_key) === mb_strtolower($categoryKey)
                );
                if ($duplicate instanceof ReferencePriceRule) {
                    return __('materials.reference_prices.rules.duplicate_key', ['key' => $categoryKey]);
                }
            } else {
                $targetRule = $lockedRules->first(
                    fn (ReferencePriceRule $r): bool => mb_strtolower($r->category_key) === mb_strtolower($categoryKey)
                );
                if ($targetRule instanceof ReferencePriceRule) {
                    Gate::authorize('update', $targetRule);
                }
            }

            $allRules = $lockedRules->map(fn (ReferencePriceRule $r): array => [
                'id' => $r->id,
                'category_key' => $r->category_key,
                'category_name' => $r->category_name,
                'dimension_min' => $r->dimension_min,
                'dimension_max' => $r->dimension_max,
                'sort_order' => $r->sort_order,
                'status' => $r->status,
            ])->all();

            if ($targetRule instanceof ReferencePriceRule) {
                foreach ($allRules as &$r) {
                    if ($r['id'] === $targetRule->id) {
                        $r['category_key'] = $categoryKey;
                        $r['category_name'] = $categoryName;
                        $r['dimension_min'] = $dimMin;
                        $r['dimension_max'] = $dimMax;
                        break;
                    }
                }
                unset($r);
            } else {
                $allRules[] = [
                    'id' => null,
                    'category_key' => $categoryKey,
                    'category_name' => $categoryName,
                    'dimension_min' => $dimMin,
                    'dimension_max' => $dimMax,
                    'sort_order' => count($allRules) + 1,
                    'status' => ReferencePriceRule::STATUS_ACTIVE,
                ];
            }

            $errors = $this->ruleImportService->validateRuleIntervals($allRules);
            if (! empty($errors)) {
                return implode(', ', $errors);
            }

            usort($allRules, fn (array $a, array $b): int => $a['dimension_min'] <=> $b['dimension_min']);

            $userId = $request->user()->id;
            $orderMap = [];

            foreach ($allRules as $idx => $r) {
                $sortOrder = $idx + 1;
                if ($r['id'] === null) {
                    $created = ReferencePriceRule::create([
                        'category_key' => $r['category_key'],
                        'category_name' => $r['category_name'],
                        'dimension_min' => $r['dimension_min'],
                        'dimension_max' => $r['dimension_max'],
                        'sort_order' => $sortOrder,
                        'status' => $r['status'],
                        'created_by' => $userId,
                        'updated_by' => $userId,
                    ]);
                    MasterDataAuditLog::record($created, MasterDataAuditLog::CREATED, null, $created->getAttributes(), $request->user());
                } else {
                    $orderMap[$r['id']] = $sortOrder;
                    if ($targetRule instanceof ReferencePriceRule && $r['id'] === $targetRule->id) {
                        $before = $targetRule->getAttributes();
                        $targetRule->update([
                            'category_key' => $categoryKey,
                            'category_name' => $categoryName,
                            'dimension_min' => $dimMin,
                            'dimension_max' => $dimMax,
                            'sort_order' => $sortOrder,
                            'created_by' => $targetRule->created_by ?? $userId,
                            'updated_by' => $userId,
                        ]);
                        MasterDataAuditLog::record($targetRule, MasterDataAuditLog::UPDATED, $before, $targetRule->getAttributes(), $request->user());
                    }
                }
            }

            foreach ($lockedRules as $existingRule) {
                if ($targetRule instanceof ReferencePriceRule && $existingRule->id === $targetRule->id) {
                    continue;
                }
                $expectedOrder = $orderMap[$existingRule->id] ?? null;
                if ($expectedOrder !== null && (int) $existingRule->sort_order !== $expectedOrder) {
                    $existingRule->timestamps = false;
                    $existingRule->forceFill(['sort_order' => $expectedOrder])->saveQuietly();
                    $existingRule->timestamps = true;
                }
            }

            return null;
        });

        if ($errorMessage !== null) {
            return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'rules'])
                ->withInput()
                ->with('error', $errorMessage);
        }

        $this->resetRuleCaches();

        return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'rules'])
            ->with('success', __('materials.reference_prices.rules.saved_success'));
    }

    public function toggleCategoryStatus(Request $request, ReferencePriceRule $rule): JsonResponse|RedirectResponse
    {
        Gate::authorize('update', $rule);

        $errorMessage = DB::transaction(function () use ($request, $rule): ?string {
            $lockedRules = ReferencePriceRule::query()
                ->orderBy('dimension_min')
                ->lockForUpdate()
                ->get();

            $lockedRule = $lockedRules->firstWhere('id', $rule->id);
            if (! $lockedRule instanceof ReferencePriceRule) {
                abort(404);
            }

            $targetStatus = $lockedRule->status === ReferencePriceRule::STATUS_ACTIVE
                ? ReferencePriceRule::STATUS_INACTIVE
                : ReferencePriceRule::STATUS_ACTIVE;

            if ($targetStatus === ReferencePriceRule::STATUS_ACTIVE) {
                $activeRules = $lockedRules
                    ->filter(fn (ReferencePriceRule $r): bool => $r->id !== $lockedRule->id && $r->status === ReferencePriceRule::STATUS_ACTIVE)
                    ->map(fn (ReferencePriceRule $r): array => [
                        'category_key' => $r->category_key,
                        'dimension_min' => $r->dimension_min,
                        'dimension_max' => $r->dimension_max,
                        'status' => $r->status,
                    ])
                    ->values()
                    ->all();

                $activeRules[] = [
                    'category_key' => $lockedRule->category_key,
                    'dimension_min' => $lockedRule->dimension_min,
                    'dimension_max' => $lockedRule->dimension_max,
                    'status' => ReferencePriceRule::STATUS_ACTIVE,
                ];

                $errors = $this->ruleImportService->validateRuleIntervals($activeRules);
                if (! empty($errors)) {
                    return implode(', ', $errors);
                }
            }

            $before = $lockedRule->getAttributes();
            $lockedRule->update([
                'status' => $targetStatus,
                'updated_by' => $request->user()->id,
            ]);
            MasterDataAuditLog::record($lockedRule, MasterDataAuditLog::STATUS_CHANGED, $before, $lockedRule->getAttributes(), $request->user());

            return null;
        });

        if ($errorMessage !== null) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $errorMessage], 422);
            }

            return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'rules'])
                ->with('error', $errorMessage);
        }

        $this->resetRuleCaches();

        $message = __('materials.reference_prices.rules.toggle_success');
        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'rules'])
            ->with('success', $message);
    }

    public function destroyCategory(Request $request, ReferencePriceRule $rule): JsonResponse|RedirectResponse
    {
        Gate::authorize('delete', $rule);

        DB::transaction(function () use ($request, $rule): void {
            $lockedRules = ReferencePriceRule::query()
                ->orderBy('dimension_min')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedRule = $lockedRules->firstWhere('id', $rule->id);
            if (! $lockedRule instanceof ReferencePriceRule) {
                abort(404);
            }

            $before = $lockedRule->getAttributes();
            $deletedId = $lockedRule->id;
            $lockedRule->delete();

            MasterDataAuditLog::record($lockedRule, MasterDataAuditLog::DELETED, $before, null, $request->user());

            $remaining = $lockedRules->reject(fn (ReferencePriceRule $r): bool => $r->id === $deletedId)->values();
            foreach ($remaining as $index => $existingRule) {
                $expectedOrder = $index + 1;
                if ((int) $existingRule->sort_order !== $expectedOrder) {
                    $existingRule->timestamps = false;
                    $existingRule->forceFill(['sort_order' => $expectedOrder])->saveQuietly();
                    $existingRule->timestamps = true;
                }
            }
        });

        $this->resetRuleCaches();

        $message = __('materials.reference_prices.rules.deleted_success');

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'rules'])
            ->with('success', $message);
    }

    private function resetRuleCaches(): void
    {
        if (app()->resolved(ReferencePriceRuleResolver::class)) {
            app(ReferencePriceRuleResolver::class)->reset();
        }
        if (app()->resolved(HistoricalReferencePriceService::class)) {
            app(HistoricalReferencePriceService::class)->clearMemo();
        }
    }

    public function store(SaveMaterialReferencePriceRequest $request): RedirectResponse
    {
        $this->prices->create($request->payload(), $request->user());

        return redirect()->route($this->resolveIndexRouteName($request), ['tab' => 'legacy'])
            ->with('success', __('materials.reference_prices.created'));
    }

    public function supersede(SupersedeMaterialReferencePriceRequest $request, MaterialReferencePrice $referencePrice): RedirectResponse
    {
        $this->prices->supersede($referencePrice, $request->validated(), $request->user());

        return back()->with('success', __('materials.reference_prices.superseded'));
    }

    public function void(VoidMaterialReferencePriceRequest $request, MaterialReferencePrice $referencePrice): RedirectResponse
    {
        $this->prices->void($referencePrice, $request->validated('void_reason'), $request->user());

        return back()->with('success', __('materials.reference_prices.voided'));
    }

    public function notes(Request $request, MaterialReferencePrice $referencePrice): RedirectResponse
    {
        Gate::authorize('updateNotes', $referencePrice);
        $validated = $request->validate(['notes' => ['nullable', 'string', 'max:1000']]);
        $this->prices->updateNotes($referencePrice, $validated['notes'] ?? null, $request->user());

        return back()->with('success', __('materials.reference_prices.notes_saved'));
    }

    public function resolveIndexRoutePrefix(Request $request): string
    {
        return $request->user()?->role === 'admin'
            ? 'admin.reference-prices'
            : 'purchasing.master-data.reference-prices';
    }

    public function resolveIndexRouteName(Request $request): string
    {
        return $this->resolveIndexRoutePrefix($request).'.index';
    }
}
