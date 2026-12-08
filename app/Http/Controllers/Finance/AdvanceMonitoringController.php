<?php

namespace App\Http\Controllers\Finance;

use App\Exports\AdvanceMonitoringExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\AdvancedExportRequest;
use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters;
use App\Models\Department;
use App\Models\GaClaim;
use App\Support\Export\ExportOptionsResolver;
use App\Support\ExportConfirmation;
use App\Support\ExportDispatcher;
use App\Support\Grid\AdvanceMonitoringGridBuilder;
use App\Support\Grid\GridResponse;
use App\Support\PortalPath;
use App\Support\ServerTabsResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Finance monitoring of Advance Payment requests by settlement state, so nobody has to open each
 * advance to know whether it is settled (docs/plans/IMPLEMENTATION-PLAN-ADVANCE-MONITORING-20261202.md).
 */
class AdvanceMonitoringController extends Controller
{
    /** Export key fixed by the controller (audience `finance`), never taken from the request. */
    public const EXPORT_KEY = 'finance.ga-advances';

    public function index(Request $request, AdvanceMonitoringGridBuilder $grid): View|JsonResponse
    {
        Gate::authorize('monitorAdvances', GaClaim::class);

        $filters = AdvanceMonitoringFilters::validated($request);
        $queue = (string) $filters['queue'];

        $queueCounts = [];
        foreach (array_keys(AdvanceMonitoringFilters::QUEUES) as $key) {
            $queueCounts[$key] = AdvanceMonitoringFilters::apply(GaClaim::query(), ['queue' => $key] + $filters)->count();
        }

        $ssr = $grid->ssrPayload($request, $filters);
        $departmentId = AdvanceMonitoringFilters::departmentId($filters);

        $viewData = [
            ...$ssr,
            'queue' => $queue,
            'queueCounts' => $queueCounts,
            'filters' => $filters,
            'filterDepartments' => Department::query()->orderBy('name')->get(['id', 'name', 'is_active']),
            'selectedDepartment' => $departmentId !== null ? Department::query()->find($departmentId, ['id', 'name']) : null,
            'alertDays' => GaClaim::advanceSettlementAlertDays(),
        ];

        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('finance.ga-claims.advances._content', $viewData)->render(),
                $queue,
                $request,
                ['nav' => view('finance.ga-claims.advances._tabs', $viewData)->render()],
            )->header('Cache-Control', 'private, no-store');
        }

        return view('finance.ga-claims.advances.index', $viewData);
    }

    public function gridData(Request $request, AdvanceMonitoringGridBuilder $grid): GridResponse
    {
        Gate::authorize('monitorAdvances', GaClaim::class);

        $filters = AdvanceMonitoringFilters::validated($request);

        return $grid->gridResponse($request, $filters);
    }

    /** GET shows the confirmation; POST queues the export with the page's queue and filters. */
    public function export(AdvancedExportRequest $request): JsonResponse|RedirectResponse|View
    {
        Gate::authorize('monitorAdvances', GaClaim::class);

        $user = $request->user();
        $filters = AdvanceMonitoringFilters::validated($request);
        $label = __('exports.job_labels.advance_monitoring_list');

        if ($request->isMethod('get')) {
            return ExportConfirmation::make($request, $label);
        }

        $job = ExportDispatcher::dispatch(
            $label,
            AdvanceMonitoringExport::class,
            [$user->id, $filters],
            'advance-monitoring-'.now()->format('Ymd-His').'.xlsx', // biz-time:ignore instant filename
            $request->exportOptions(self::EXPORT_KEY) ?? ExportOptionsResolver::resolve(self::EXPORT_KEY, $user, []),
        );

        if ($request->wantsJson()) {
            return response()->json([
                'message' => __('ga.monitoring.export_queued'),
                'export_job_id' => $job->getRouteKey(),
                'exports_url' => PortalPath::routePath('exports.index', [], $request),
                'status_url' => PortalPath::routePath('exports.status', $job, $request),
                'cancel_url' => PortalPath::routePath('exports.cancel', $job, $request),
            ], 202);
        }

        return redirect()->route('exports.index')->with('success', __('ga.monitoring.export_queued'));
    }
}
