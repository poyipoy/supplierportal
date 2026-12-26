<?php

namespace App\Http\Controllers;

use App\Exports\AdvanceMonitoringExport;
use App\Exports\ImportSupplierScorecardExport;
use App\Exports\LocalInvoicesExport;
use App\Exports\NegotiationEvidenceExport;
use App\Exports\PaymentBatchDrpExport;
use App\Exports\PaymentBatchTransferExport;
use App\Exports\PaymentVouchersExport;
use App\Exports\PurchaseOrderDetailExport;
use App\Exports\PurchaseRequisitionDetailExport;
use App\Exports\QuotationDetailExport;
use App\Models\ExportJob;
use App\Models\User;
use App\Services\ExportProgressService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Export\ExportDefinitions;
use App\Support\Export\ExportOptions;
use App\Support\Export\ExportOptionsResolver;
use App\Support\ExportDispatcher;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ExportDownloadController extends Controller
{
    private const LOCAL_EXPORT_CLASSES = [
        AdvanceMonitoringExport::class,
        LocalInvoicesExport::class,
        PaymentBatchDrpExport::class,
        PaymentBatchTransferExport::class,
    ];

    /**
     * Payment Voucher lists are shared by Finance, Purchasing, and GA, so the
     * Local/Import split below must not hide or block them from any of those roles.
     */
    private const SHARED_STAFF_EXPORT_CLASSES = [
        PaymentVouchersExport::class,
    ];

    private const FILTERABLE_STATUSES = [
        ExportJob::STATUS_QUEUED,
        ExportJob::STATUS_PROCESSING,
        ExportJob::STATUS_COMPLETED,
        ExportJob::STATUS_FAILED,
        ExportJob::STATUS_CANCELLED,
    ];

    private const FILTERABLE_FORMATS = ['xlsx', 'csv'];

    public function index(Request $request, UserPreferenceService $preferences)
    {
        $statusFilter = $request->query('status');
        $statusFilter = is_string($statusFilter) && in_array($statusFilter, self::FILTERABLE_STATUSES, true)
            ? $statusFilter
            : null;

        $formatFilter = $request->query('format');
        $formatFilter = is_string($formatFilter) && in_array($formatFilter, self::FILTERABLE_FORMATS, true)
            ? $formatFilter
            : null;

        $baseQuery = $this->scopedBaseQuery($request);

        $hasPending = (clone $baseQuery)
            ->when($statusFilter !== null, fn ($query) => $query->where('status', $statusFilter))
            ->when($formatFilter !== null, fn ($query) => $query->where('format', $formatFilter))
            ->whereIn('status', [ExportJob::STATUS_QUEUED, ExportJob::STATUS_PROCESSING])
            ->exists();

        if ($request->wantsJson()) {
            $jobs = (clone $baseQuery)
                ->when($statusFilter !== null, fn ($query) => $query->where('status', $statusFilter))
                ->when($formatFilter !== null, fn ($query) => $query->where('format', $formatFilter))
                ->latest()
                ->orderByDesc('id')
                ->paginate(20)
                ->withQueryString();

            $items = $jobs->getCollection()
                ->map(fn (ExportJob $exportJob) => $this->serialize($exportJob, $request))
                ->values();

            return response()->json([
                'data' => $items,
                'has_pending' => $hasPending,
            ]);
        }

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        $initialSearch = trim((string) $request->query('search', ''));
        $initialFilters = [];
        if ($statusFilter !== null) {
            $initialFilters['status'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => $statusFilter,
            ];
        }
        if ($formatFilter !== null) {
            $initialFilters['format'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => $formatFilter,
            ];
        }

        return view('exports.index', [
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'exports.history', $request),
            'gridColumns' => $this->gridColumnDefinitions(),
            'initialSearch' => $initialSearch,
            'initialFilters' => $initialFilters,
            'hasPending' => $hasPending,
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for user export history.
     * STRICT ISOLATION: scoped to `export_jobs.user_id = auth()->id()` and Local/Import domain boundaries.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $statusFilter = $request->query('status');
        $statusFilter = is_string($statusFilter) && in_array($statusFilter, self::FILTERABLE_STATUSES, true)
            ? $statusFilter
            : null;

        $formatFilter = $request->query('format');
        $formatFilter = is_string($formatFilter) && in_array($formatFilter, self::FILTERABLE_FORMATS, true)
            ? $formatFilter
            : null;

        $gridRequest = GridRequest::fromHttpRequest($request);
        $baseQuery = $this->scopedBaseQuery($request)
            ->when($statusFilter !== null, static fn (Builder $q) => $q->where('export_jobs.status', $statusFilter))
            ->when($formatFilter !== null, static fn (Builder $q) => $q->where('export_jobs.format', $formatFilter));

        $hasPending = (clone $baseQuery)
            ->whereIn('export_jobs.status', [ExportJob::STATUS_QUEUED, ExportJob::STATUS_PROCESSING])
            ->exists();

        $page = GridQueryApplier::apply(
            query: $baseQuery,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('export_jobs.created_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('export_jobs.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (ExportJob $exportJob) use ($request, $regionalFormatter): array {
                $status = (string) $exportJob->status;
                $tone = match ($status) {
                    ExportJob::STATUS_QUEUED => 'neutral',
                    ExportJob::STATUS_PROCESSING => 'info',
                    ExportJob::STATUS_COMPLETED => 'success',
                    ExportJob::STATUS_CANCELLED => 'warning',
                    default => 'error',
                };

                $statusSubtitle = null;
                $statusSubtitleTone = null;
                if ($exportJob->isPending()) {
                    $parts = [];
                    if (is_numeric($exportJob->progress)) {
                        $parts[] = max(0, min(100, (int) $exportJob->progress)).'%';
                    }
                    $totalRows = max(0, (int) ($exportJob->total_rows ?? 0));
                    if ($totalRows > 0) {
                        $processedRows = max(0, (int) ($exportJob->processed_rows ?? 0));
                        $parts[] = __('common.export_history.rows_progress', [
                            'processed' => number_format($processedRows),
                            'total' => number_format($totalRows),
                        ]);
                    }
                    if ($parts !== []) {
                        $statusSubtitle = implode(' · ', $parts);
                    }
                } elseif ($status === ExportJob::STATUS_FAILED) {
                    $statusSubtitle = $this->safeFailureMessage($exportJob);
                    $statusSubtitleTone = 'error';
                }

                $format = (string) ($exportJob->format ?? 'xlsx');
                $menuAllowed = ExportDefinitions::menuAllowsClass((string) $exportJob->export_class, $request->user());
                $downloadUrl = $menuAllowed && $exportJob->isDownloadable()
                    ? PortalPath::routePath('exports.download', $exportJob, $request)
                    : null;
                $cancelUrl = $exportJob->isPending()
                    ? PortalPath::routePath('exports.cancel', $exportJob, $request)
                    : null;
                $rerunUrl = $menuAllowed && $this->canRerun($exportJob)
                    ? PortalPath::routePath('exports.rerun', $exportJob, $request)
                    : null;

                $actions = [];
                if ($downloadUrl !== null) {
                    $actions[] = GridAction::make(
                        key: 'download',
                        label: __('common.actions.download'),
                        url: $downloadUrl,
                        method: 'GET',
                        primary: true,
                        tone: 'success',
                        icon: 'download',
                    );
                }
                if ($cancelUrl !== null) {
                    $actions[] = GridAction::make(
                        key: 'cancel',
                        label: __('common.export_history.cancel'),
                        url: $cancelUrl,
                        method: 'POST',
                        primary: true,
                        tone: 'danger',
                        icon: 'x',
                    );
                }
                if ($rerunUrl !== null) {
                    $actions[] = GridAction::make(
                        key: 'rerun',
                        label: __('common.export_history.rerun'),
                        url: $rerunUrl,
                        method: 'POST',
                        primary: $downloadUrl === null && $cancelUrl === null,
                        tone: 'default',
                        icon: 'rotate-cw',
                    );
                }

                $statusLabel = in_array($status, self::FILTERABLE_STATUSES, true)
                    ? __('common.export_history.'.$status)
                    : __('common.export_history.unknown');

                return GridResponse::row(
                    id: $exportJob->getRouteKey(),
                    cells: [
                        'label' => GridCells::text(
                            raw: $exportJob->label,
                            formatted: $exportJob->label,
                            tooltip: $exportJob->file_name,
                            subtitle: $exportJob->file_name,
                        ),
                        'format' => GridCells::status($format, strtoupper($format), 'neutral'),
                        'status' => GridCells::status(
                            raw: $status,
                            label: $statusLabel,
                            tone: $tone,
                            subtitle: $statusSubtitle,
                            subtitleTone: $statusSubtitleTone,
                        ),
                        'created_at' => GridCells::datetime(
                            raw: $exportJob->created_at,
                            formatted: $exportJob->created_at ? $regionalFormatter->timestamp($exportJob->created_at, 'datetime') : '—',
                        ),
                        'completed_at' => GridCells::datetime(
                            raw: $exportJob->completed_at,
                            formatted: $exportJob->completed_at ? $regionalFormatter->timestamp($exportJob->completed_at, 'datetime') : '—',
                        ),
                        'expires_at' => GridCells::datetime(
                            raw: $exportJob->expires_at,
                            formatted: $exportJob->expires_at ? $regionalFormatter->timestamp($exportJob->expires_at, 'datetime') : '—',
                        ),
                    ],
                    actions: $actions,
                    mmtRef: $exportJob->label,
                );
            },
            extraMeta: [
                'has_pending' => $hasPending,
            ],
        );
    }

    public function download(Request $request, ExportJob $exportJob)
    {
        $this->authorizeDomain($request, $exportJob);
        abort_unless((int) $exportJob->user_id === (int) $request->user()->getKey(), 403);
        abort_unless(ExportDefinitions::menuAllowsClass((string) $exportJob->export_class, $request->user()), 403);

        if (! $exportJob->isDownloadable()) {
            abort(404, __('exports.feedback.not_ready'));
        }

        $format = $exportJob->format ?? 'xlsx';
        abort_unless(in_array($format, ['xlsx', 'csv'], true), 404);

        $disk = Storage::disk($exportJob->disk);

        return $disk->download(
            $exportJob->file_path,
            $exportJob->file_name,
            [
                'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'no-store, private',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function status(Request $request, ExportJob $exportJob)
    {
        $this->authorizeDomain($request, $exportJob);
        abort_unless((int) $exportJob->user_id === (int) $request->user()->getKey(), 403);

        $menuAllowed = ExportDefinitions::menuAllowsClass((string) $exportJob->export_class, $request->user());
        $downloadUrl = $menuAllowed && $exportJob->isDownloadable()
            ? PortalPath::routePath('exports.download', $exportJob, $request)
            : null;

        $message = match ($exportJob->status) {
            ExportJob::STATUS_QUEUED, ExportJob::STATUS_PROCESSING => $exportJob->progressMessage(),
            ExportJob::STATUS_COMPLETED => $downloadUrl
                ? __('exports.progress.completed')
                : __('exports.feedback.unavailable'),
            ExportJob::STATUS_FAILED => $this->safeFailureMessage($exportJob),
            ExportJob::STATUS_CANCELLED => __('exports.progress.cancelled'),
            default => __('exports.feedback.unknown_status'),
        };

        return response()->json([
            'id' => $exportJob->getRouteKey(),
            'status' => $exportJob->status,
            'stage' => $exportJob->progress_stage,
            'progress' => $exportJob->progress,
            'processed_rows' => $exportJob->processed_rows,
            'total_rows' => $exportJob->total_rows,
            'message' => $message,
            'file_name' => $downloadUrl ? $exportJob->file_name : null,
            'download_url' => $downloadUrl,
            'expires_at' => $exportJob->expires_at?->toIso8601String(),
            'cancel_url' => $exportJob->isPending()
                ? PortalPath::routePath('exports.cancel', $exportJob, $request)
                : null,
            'rerun_url' => $menuAllowed && $this->canRerun($exportJob)
                ? PortalPath::routePath('exports.rerun', $exportJob, $request)
                : null,
        ]);
    }

    public function cancel(Request $request, ExportJob $exportJob, ExportProgressService $progress)
    {
        $this->authorizeDomain($request, $exportJob);
        abort_unless((int) $exportJob->user_id === (int) $request->user()->getKey(), 403);

        $cancelled = $progress->cancel((int) $exportJob->getKey());

        if (in_array($cancelled->status, [ExportJob::STATUS_COMPLETED, ExportJob::STATUS_FAILED], true)) {
            return response()->json([
                'status' => $cancelled->status,
                'message' => __('exports.feedback.already_finished'),
            ], 409);
        }

        if (! $request->wantsJson()) {
            return redirect()->route('exports.index')->with('success', $cancelled->progressMessage());
        }

        return response()->json([
            'id' => $cancelled->getRouteKey(),
            'status' => $cancelled->status,
            'stage' => $cancelled->progress_stage,
            'progress' => $cancelled->progress,
            'processed_rows' => $cancelled->processed_rows,
            'total_rows' => $cancelled->total_rows,
            'message' => $cancelled->progressMessage(),
            'file_name' => null,
            'download_url' => null,
            'cancel_url' => null,
            'rerun_url' => $this->canRerun($cancelled)
                ? PortalPath::routePath('exports.rerun', $cancelled, $request)
                : null,
        ]);
    }

    public function rerun(Request $request, ExportJob $exportJob)
    {
        $this->authorizeDomain($request, $exportJob);
        abort_unless((int) $exportJob->user_id === (int) $request->user()->getKey(), 403);
        abort_unless(ExportDefinitions::menuAllowsClass((string) $exportJob->export_class, $request->user()), 403);

        if (! $exportJob->isTerminal()) {
            if ($request->wantsJson()) {
                return response()->json([
                    'status' => $exportJob->status,
                    'message' => __('exports.feedback.cannot_rerun_pending'),
                ], 409);
            }

            return redirect()->route('exports.index')->with('error', __('exports.feedback.cannot_rerun_pending'));
        }

        if (! ExportDispatcher::isSupported($exportJob->export_class)) {
            throw ValidationException::withMessages([
                'export' => __('exports.feedback.invalid_configuration'),
            ]);
        }

        $options = null;
        if ($exportJob->export_options !== null) {
            try {
                $options = ExportOptions::fromArray($exportJob->export_options);
                ExportOptionsResolver::authorizeStored($exportJob->export_class, $request->user(), $options);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'options' => __('exports.feedback.invalid_configuration'),
                ]);
            }
        }

        $newJob = ExportDispatcher::dispatch(
            $exportJob->label,
            $exportJob->export_class,
            is_array($exportJob->export_args) ? $exportJob->export_args : [],
            $exportJob->file_name,
            $options,
        );

        if ($request->wantsJson()) {
            return response()->json([
                'message' => __('exports.feedback.rerun_queued'),
                'export_job_id' => $newJob->getRouteKey(),
                'status_url' => PortalPath::routePath('exports.status', $newJob, $request),
                'cancel_url' => PortalPath::routePath('exports.cancel', $newJob, $request),
                'exports_url' => PortalPath::routePath('exports.index', [], $request),
                'item' => $this->serialize($newJob, $request),
            ], 202);
        }

        return redirect()->route('exports.index')->with('success', __('exports.feedback.rerun_queued'));
    }

    private function scopedBaseQuery(Request $request): Builder
    {
        return ExportJob::query()
            ->where('export_jobs.user_id', $request->user()->getKey())
            ->when(
                $request->user()->isLocalOperator(),
                static fn (Builder $query) => $query->whereIn('export_jobs.export_class', [...self::LOCAL_EXPORT_CLASSES, ...self::SHARED_STAFF_EXPORT_CLASSES]),
            )
            ->when(
                ! $request->user()->isLocalOperator() && ! $request->user()->isAdmin(),
                static fn (Builder $query) => $query->whereNotIn('export_jobs.export_class', self::LOCAL_EXPORT_CLASSES),
            );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'label',
                'headerName' => __('common.export_history.export'),
                'type' => 'text',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.5,
                'minWidth' => 220,
            ],
            [
                'field' => 'format',
                'headerName' => __('table.exports.format'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'xlsx', 'label' => 'XLSX'],
                    ['value' => 'csv', 'label' => 'CSV'],
                ],
                'width' => 116,
                'minWidth' => 96,
            ],
            [
                'field' => 'status',
                'headerName' => __('common.fields.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (string $status): array => [
                        'value' => $status,
                        'label' => __('common.export_history.'.$status),
                    ],
                    self::FILTERABLE_STATUSES,
                ),
                'width' => 230,
                'minWidth' => 180,
            ],
            [
                'field' => 'created_at',
                'headerName' => __('common.export_history.created'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 180,
                'minWidth' => 152,
            ],
            [
                'field' => 'completed_at',
                'headerName' => __('table.exports.completed_at'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 180,
                'minWidth' => 152,
            ],
            [
                'field' => 'expires_at',
                'headerName' => __('table.exports.expires_at'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 180,
                'minWidth' => 152,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.export_history.actions'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 196,
                'minWidth' => 164,
            ],
        ];
    }

    private function gridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text(
                key: 'label',
                dbColumn: 'export_jobs.label',
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->where(static function (Builder $group) use ($term): void {
                        GridQueryApplier::applyLike($group, 'export_jobs.label', $term, GridFilterCriterion::OP_CONTAINS, false, 'and');
                        GridQueryApplier::applyLike($group, 'export_jobs.file_name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    });
                },
            ),
            GridColumn::enum(
                key: 'format',
                dbColumn: 'export_jobs.format',
                allowedValues: self::FILTERABLE_FORMATS,
                searchable: false,
                filterable: true,
                sortable: true,
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'export_jobs.status',
                allowedValues: self::FILTERABLE_STATUSES,
                searchable: false,
                filterable: true,
                sortable: true,
            ),
            GridColumn::datetime('created_at', 'export_jobs.created_at', filterable: true, sortable: true),
            GridColumn::datetime('completed_at', 'export_jobs.completed_at', filterable: true, sortable: true),
            GridColumn::datetime('expires_at', 'export_jobs.expires_at', filterable: true, sortable: true),
        ]);
    }

    private function authorizeDomain(Request $request, ExportJob $exportJob): void
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAuthenticationEligible(), 403);
        abort_unless(self::domainAllows($user, (string) $exportJob->export_class), 403);
        if ($exportJob->export_class === NegotiationEvidenceExport::class) {
            abort_unless((int) $exportJob->user_id === (int) $user->id, 403);
            abort_unless((int) ($exportJob->export_args[1] ?? 0) === (int) $user->id, 403);
            (new NegotiationEvidenceExport(...$exportJob->export_args))->authorize();

            return;
        }
        if (in_array($exportJob->export_class, [
            PurchaseRequisitionDetailExport::class,
            QuotationDetailExport::class,
            PurchaseOrderDetailExport::class,
            ImportSupplierScorecardExport::class,
        ], true)) {
            $args = is_array($exportJob->export_args) ? $exportJob->export_args : [];
            $exportClass = $exportJob->export_class;
            (new $exportClass(...$args))->authorizeUser($user);
        }
    }

    /**
     * The Local/Import split for an export class. Also used by dlq:replay, so a
     * replayed export obeys the same rule as a rerun from the export center.
     */
    public static function domainAllows(User $user, string $exportClass): bool
    {
        $local = in_array($exportClass, self::LOCAL_EXPORT_CLASSES, true);
        $shared = in_array($exportClass, self::SHARED_STAFF_EXPORT_CLASSES, true);

        if ($user->isLocalOperator() && ! $local && ! $shared) {
            return false;
        }

        return ! ($local && ! $user->isLocalOperator() && ! $user->isAdmin());
    }

    private function canRerun(ExportJob $exportJob): bool
    {
        return $exportJob->isTerminal() && ExportDispatcher::isSupported($exportJob->export_class);
    }

    private function safeFailureMessage(ExportJob $exportJob): string
    {
        $raw = (string) ($exportJob->error_message ?? '');

        if (str_contains($raw, 'Export row limit exceeded')) {
            return __('exports.advanced.row_limit', ['limit' => number_format((int) config('exports.max_rows'))]);
        }

        if (str_contains($raw, 'could not be stored')) {
            return __('exports.feedback.storage_failed');
        }

        if (str_contains($raw, 'Unsupported') || str_contains($raw, 'does not accept')) {
            return __('exports.feedback.invalid_configuration');
        }

        return __('exports.progress.failed');
    }

    private function serialize(ExportJob $exportJob, ?Request $request = null): array
    {
        $user = $request?->user();
        $menuAllowed = ! $user instanceof User
            || ExportDefinitions::menuAllowsClass((string) $exportJob->export_class, $user);

        return [
            'id' => $exportJob->getRouteKey(),
            'label' => $exportJob->label,
            'status' => $exportJob->status,
            'stage' => $exportJob->progress_stage,
            'progress' => $exportJob->progress,
            'processed_rows' => $exportJob->processed_rows,
            'total_rows' => $exportJob->total_rows,
            'file_name' => $exportJob->file_name,
            'format' => $exportJob->format ?? 'xlsx',
            'failure_message' => $exportJob->status === ExportJob::STATUS_FAILED
                ? $this->safeFailureMessage($exportJob)
                : null,
            'created_at' => $exportJob->created_at?->toIso8601String(),
            'completed_at' => $exportJob->completed_at?->toIso8601String(),
            'expires_at' => $exportJob->expires_at?->toIso8601String(),
            'download_url' => $menuAllowed && $exportJob->isDownloadable()
                ? PortalPath::routePath('exports.download', $exportJob, $request)
                : null,
            'cancel_url' => $exportJob->isPending()
                ? PortalPath::routePath('exports.cancel', $exportJob, $request)
                : null,
            'rerun_url' => $menuAllowed && $this->canRerun($exportJob)
                ? PortalPath::routePath('exports.rerun', $exportJob, $request)
                : null,
        ];
    }
}
