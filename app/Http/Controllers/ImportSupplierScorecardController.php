<?php

namespace App\Http\Controllers;

use App\Data\Scorecard\ImportSupplierScorecardData;
use App\Data\Scorecard\ScorecardPeriod;
use App\Exports\ImportSupplierScorecardExport;
use App\Models\Supplier;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Services\Scorecard\ImportSupplierScorecardService;
use App\Services\Scorecard\ScorecardMath;
use App\Services\VendorMaster\ImportSupplierLegalDocumentService;
use App\Support\ExportConfirmation;
use App\Support\ExportDispatcher;
use App\Support\PortalPath;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ImportSupplierScorecardController extends Controller
{
    private const ALLOWED_GRADES = ['A', 'B', 'C', 'N/A'];

    public function __construct(
        private readonly ImportSupplierScorecardService $scorecardService,
        private readonly ImportSupplierLegalDocumentService $legalDocumentService,
        private readonly RegionalDisplayFormatter $regionalFormatter,
    ) {}

    /**
     * Multi-supplier "Dashboard Performa Supplier Impor" (Purchasing & Admin only).
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewImportScorecard', Supplier::class);

        $period = ScorecardPeriod::fromInput($request->query('period'));
        $gradeFilter = $this->resolveGradeFilter($request->query('grade'));
        $search = trim((string) $request->query('search', ''));

        $suppliers = User::importEligible()
            ->with('supplier')
            ->orderBy('name')
            ->get();

        $allScorecards = array_values($this->scorecardService->evaluateMany($suppliers, $period));

        // Sort graded suppliers highest-score first, followed by N/A suppliers alphabetically.
        usort($allScorecards, static function (ImportSupplierScorecardData $a, ImportSupplierScorecardData $b): int {
            if ($a->hasSufficientData !== $b->hasSufficientData) {
                return $a->hasSufficientData ? -1 : 1;
            }
            if ($a->hasSufficientData && $a->totalScoreExact !== null && $b->totalScoreExact !== null) {
                $cmp = bccomp($b->totalScoreExact, $a->totalScoreExact, 12);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return strcasecmp($a->companyName, $b->companyName);
        });

        $gradeCounts = ['A' => 0, 'B' => 0, 'C' => 0, 'N/A' => 0];
        $gradedExactScores = [];
        foreach ($allScorecards as $sc) {
            if (isset($gradeCounts[$sc->grade])) {
                $gradeCounts[$sc->grade]++;
            }
            if ($sc->hasSufficientData && $sc->totalScoreExact !== null) {
                $gradedExactScores[] = $sc->totalScoreExact;
            }
        }

        $filtered = array_values(array_filter(
            $allScorecards,
            static function (ImportSupplierScorecardData $sc) use ($gradeFilter, $search): bool {
                if ($gradeFilter !== null && $sc->grade !== $gradeFilter) {
                    return false;
                }
                if ($search !== '') {
                    $needle = mb_strtolower($search);

                    return str_contains(mb_strtolower($sc->companyName), $needle)
                        || str_contains(mb_strtolower($sc->supplierName), $needle)
                        || str_contains(mb_strtolower($sc->email), $needle);
                }

                return true;
            },
        ));

        $perPage = 12;
        $currentPage = max(1, (int) $request->query('page', 1));
        $pageItems = array_slice($filtered, ($currentPage - 1) * $perPage, $perPage);
        $paginator = new LengthAwarePaginator(
            items: $pageItems,
            total: count($filtered),
            perPage: $perPage,
            currentPage: $currentPage,
            options: ['path' => $request->url(), 'query' => $request->query()],
        );

        $routePrefix = $request->user()->isAdmin() ? 'admin' : 'purchasing';

        return view('scorecard.index', [
            'scorecards' => $paginator,
            'period' => $period,
            'gradeFilter' => $gradeFilter,
            'search' => $search,
            'totalSuppliers' => count($allScorecards),
            'gradeCounts' => $gradeCounts,
            'averageScoreDisplay' => $gradedExactScores !== []
                ? ScorecardMath::roundDisplay((string) ScorecardMath::avg($gradedExactScores))
                : null,
            'routePrefix' => $routePrefix,
            'regionalFormatter' => $this->regionalFormatter,
        ]);
    }

    /**
     * Detailed 6-KPI audit breakdown ("Detail >>") for Purchasing & Admin.
     */
    public function show(Request $request, User $vendor): View
    {
        Gate::authorize('viewImportScorecard', Supplier::class);
        abort_unless($vendor->isImportEligible(), 404);

        $vendor->loadMissing('supplier');
        $period = ScorecardPeriod::fromInput($request->query('period'));
        $scorecard = $this->scorecardService->evaluate($vendor, $period);
        $legalSummary = $this->legalDocumentService->summaryForSupplier($vendor, $period->evaluationDateString());
        $routePrefix = $request->user()->isAdmin() ? 'admin' : 'purchasing';

        return view('scorecard.show', [
            'vendor' => $vendor,
            'scorecard' => $scorecard,
            'period' => $period,
            'legalSummary' => $legalSummary,
            'mode' => 'internal',
            'routePrefix' => $routePrefix,
            'canExport' => true,
            'regionalFormatter' => $this->regionalFormatter,
        ]);
    }

    /**
     * Self-service "Detail >>" view for the authenticated Import Supplier (strictly own data, NO Export XLSX).
     */
    public function supplierShow(Request $request): View
    {
        /** @var User $supplier */
        $supplier = $request->user();
        abort_unless($supplier->isImportEligible(), 403);

        $supplier->loadMissing('supplier');
        $period = ScorecardPeriod::fromInput($request->query('period'));
        $scorecard = $this->scorecardService->evaluate($supplier, $period);
        $legalSummary = $this->legalDocumentService->summaryForSupplier($supplier, $period->evaluationDateString());

        return view('scorecard.show', [
            'vendor' => $supplier,
            'scorecard' => $scorecard,
            'period' => $period,
            'legalSummary' => $legalSummary,
            'mode' => 'supplier',
            'routePrefix' => 'supplier',
            'canExport' => false,
            'regionalFormatter' => $this->regionalFormatter,
        ]);
    }

    /**
     * Async 7-sheet XLSX export (Purchasing & Admin ONLY).
     */
    public function export(Request $request): JsonResponse|RedirectResponse|View
    {
        Gate::authorize('exportImportScorecard', Supplier::class);

        $period = ScorecardPeriod::fromInput($request->input('period', $request->query('period')));
        $gradeFilter = $this->resolveGradeFilter($request->input('grade', $request->query('grade')));
        $searchFilter = trim((string) $request->input('search', $request->query('search', '')));

        $vendor = null;
        $rawVendor = $request->input('vendor', $request->query('vendor'));
        if ($rawVendor !== null && trim((string) $rawVendor) !== '') {
            $rawVendorStr = trim((string) $rawVendor);
            abort_if(ctype_digit($rawVendorStr), 404);
            $resolved = (new User)->resolveRouteBinding($rawVendorStr);
            abort_unless($resolved instanceof User && $resolved->isImportEligible(), 404);
            $vendor = $resolved->loadMissing('supplier');
        }

        $label = $vendor !== null
            ? __('scorecard.export.label_single', [
                'supplier' => $vendor->supplier?->company_name ?: $vendor->name,
                'months' => $period->months,
            ])
            : __('scorecard.export.label_all', ['months' => $period->months]);

        if ($request->isMethod('get')) {
            return ExportConfirmation::make($request, $label);
        }

        $slug = $vendor !== null
            ? Str::slug($vendor->supplier?->company_name ?: $vendor->name)
            : 'all-import-suppliers';
        $fileName = "import_supplier_scorecard_{$slug}_{$period->months}m_".now()->format('Ymd_His').'.xlsx'; // biz-time:ignore instant filename

        $exportJob = ExportDispatcher::dispatch(
            $label,
            ImportSupplierScorecardExport::class,
            [
                (int) $request->user()->id,
                $vendor?->id,
                $period->months,
                $period->evaluationDateString(),
                $gradeFilter,
                $searchFilter !== '' ? $searchFilter : null,
            ],
            $fileName,
        );

        $message = __('purchasing.copy.the_export_request_was_accepted_the_file_will_download_automatically_when_ready');
        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'export_job_id' => $exportJob->getRouteKey(),
                'exports_url' => PortalPath::routePath('exports.index', [], $request),
                'status_url' => PortalPath::routePath('exports.status', $exportJob, $request),
                'cancel_url' => PortalPath::routePath('exports.cancel', $exportJob, $request),
            ], 202);
        }

        return back()->with('info', $message);
    }

    private function resolveGradeFilter(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $normalized = strtoupper(trim($raw));

        return in_array($normalized, self::ALLOWED_GRADES, true) ? $normalized : null;
    }
}
