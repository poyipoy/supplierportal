<?php

namespace App\Http\Controllers\LocalSupplier;

use App\Http\Controllers\Controller;
use App\Http\Requests\SupplierAudit\SaveSupplierAuditAnswersRequest;
use App\Models\SupplierAudit;
use App\Services\RegionalDisplayFormatter;
use App\Services\SupplierAudit\SupplierAuditAnswerService;
use App\Services\SupplierAudit\SupplierAuditInvoiceGate;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SupplierAuditController extends Controller
{
    public function index(Request $request, UserPreferenceService $preferences, RegionalDisplayFormatter $regionalFormatter)
    {
        Gate::authorize('viewAny', SupplierAudit::class);

        $user = $request->user();
        $activeAudit = SupplierAudit::query()
            ->where('supplier_id', $user->id)
            ->active()
            ->with(['answers', 'latestResult'])
            ->latest('id')
            ->first();

        $userPrefs = $user ? $preferences->for($user) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $initialGrid = $this->buildGridResponse($request, $regionalFormatter, $pageSize)->toArray();

        return view('local-supplier.supplier-audits.index', [
            'activeAudit' => $activeAudit,
            'progress' => $activeAudit?->progress(),
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($user, 'local_supplier.supplier_audits', $request),
            'gridColumns' => $this->gridColumns(),
            'gridInitialRows' => $initialGrid['data'],
            'gridInitialPagination' => $initialGrid['pagination'],
        ]);
    }

    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        Gate::authorize('viewAny', SupplierAudit::class);

        return $this->buildGridResponse($request, $regionalFormatter);
    }

    private function buildGridResponse(Request $request, RegionalDisplayFormatter $regionalFormatter, ?int $defaultPerPage = null): GridResponse
    {
        $user = $request->user();
        $activeAuditId = SupplierAudit::query()
            ->where('supplier_id', $user->id)
            ->active()
            ->latest('id')
            ->value('id');

        $query = SupplierAudit::query()
            ->where('supplier_audits.supplier_id', (int) $user->id)
            ->when($activeAuditId !== null, fn (Builder $q) => $q->whereKeyNot($activeAuditId));

        $gridRequest = GridRequest::fromHttpRequest($request, defaultPerPage: $defaultPerPage ?? GridRequest::DEFAULT_PAGE_SIZE);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('supplier_audits.id');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('supplier_audits.id');
            },
        );

        $response = GridResponse::fromPage($page, static function (SupplierAudit $audit) use ($request, $regionalFormatter): array {
            $showUrl = PortalPath::routePath('local-supplier.supplier-audits.show', $audit, $request);

            return GridResponse::row(
                id: $audit->getRouteKey(),
                cells: [
                    'period_label' => GridCells::link(
                        $audit->period_label,
                        $showUrl,
                    ),
                    'status' => GridCells::status(
                        $audit->status,
                        StatusHelper::supplierAuditLabel($audit->status),
                        StatusHelper::supplierAuditTone($audit->status),
                    ),
                    'submitted_at' => GridCells::datetime(
                        $audit->submitted_at,
                        formatted: $audit->submitted_at ? $regionalFormatter->timestamp($audit->submitted_at) : '—',
                    ),
                ],
                actions: [
                    GridAction::make(
                        key: 'detail',
                        label: __('common.actions.details'),
                        url: $showUrl,
                        primary: true,
                    ),
                ],
                mmtRef: $audit->period_label,
            );
        });

        PurchasingNavigation::rememberRowWindow('local-supplier.supplier-audits.index', $response->rows);

        return $response;
    }

    public function show(SupplierAudit $supplierAudit)
    {
        Gate::authorize('view', $supplierAudit);

        $supplierAudit->load(['template', 'answers', 'latestResult']);

        return view('local-supplier.supplier-audits.show', [
            'audit' => $supplierAudit,
            'sections' => $supplierAudit->answerSections(),
            'progress' => $supplierAudit->progress(),
            'recordNav' => PurchasingNavigation::recordWindowNavigation('local-supplier.supplier-audits.index', 'local-supplier.supplier-audits.show', $supplierAudit->getRouteKey()),
        ]);
    }

    public function edit(Request $request, SupplierAudit $supplierAudit, SupplierAuditInvoiceGate $invoiceGate): mixed
    {
        Gate::authorize('view', $supplierAudit);

        if (! Gate::allows('fill', $supplierAudit)) {
            return redirect()->route('local-supplier.supplier-audits.show', $supplierAudit)
                ->with('info', __('supplier_audit.errors.locked'));
        }

        $supplierAudit->load(['template', 'answers']);

        return view('local-supplier.supplier-audits.edit', [
            'audit' => $supplierAudit,
            'steps' => $supplierAudit->answerSteps(),
            'progress' => $supplierAudit->progress(),
            'invoiceBlocked' => (bool) $invoiceGate->blockingAudit($request->user())?->is($supplierAudit),
        ]);
    }

    /**
     * Autosave draft (U2): hanya baris yang berubah, selalu sebagai draft. Submit tetap lewat update().
     */
    public function autosave(SaveSupplierAuditAnswersRequest $request, SupplierAudit $supplierAudit, SupplierAuditAnswerService $service, RegionalDisplayFormatter $formatter): JsonResponse
    {
        abort_if($request->isSubmit(), 422);

        $audit = $service->save($request->user(), $supplierAudit, (array) ($request->validated()['answers'] ?? []), false);
        $savedAt = now();

        return response()->json([
            'saved_at' => $savedAt->toIso8601String(),
            'saved_label' => $formatter->businessTime($savedAt, 'H:i'),
            'progress' => $audit->progress(),
            'status' => $audit->status,
        ]);
    }

    public function update(SaveSupplierAuditAnswersRequest $request, SupplierAudit $supplierAudit, SupplierAuditAnswerService $service): JsonResponse|RedirectResponse
    {
        $submit = $request->isSubmit();
        $audit = $service->save($request->user(), $supplierAudit, (array) ($request->validated()['answers'] ?? []), $submit);

        $url = $submit
            ? route('local-supplier.supplier-audits.show', $audit)
            : route('local-supplier.supplier-audits.edit', $audit);
        $message = __($submit ? 'supplier_audit.flash.submitted' : 'supplier_audit.flash.draft_saved');

        if ($request->expectsJson()) {
            session()->flash('success', $message);

            return response()->json(['redirect' => $url]);
        }

        return redirect()->to($url)->with('success', $message);
    }

    private function gridColumnMap(): GridColumnMap
    {
        return new GridColumnMap([
            GridColumn::text('period_label', dbColumn: 'supplier_audits.period_label', searchable: true, sortable: true, filterable: true),
            GridColumn::enum('status', dbColumn: 'supplier_audits.status', allowedValues: SupplierAudit::STATUSES, sortable: true, filterable: true),
            GridColumn::datetime('submitted_at', dbColumn: 'supplier_audits.submitted_at', sortable: true, filterable: true),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumns(): array
    {
        return [
            [
                'field' => 'period_label',
                'headerName' => __('supplier_audit.fields.period'),
                'type' => 'link',
                'minWidth' => 200,
                'flex' => 1.4,
                'sortable' => true,
                'filter' => 'text',
                'pinned' => 'left',
                'lockPinned' => true,
                'required' => true,
            ],
            [
                'field' => 'status',
                'headerName' => __('supplier_audit.fields.status'),
                'type' => 'status',
                'minWidth' => 160,
                'width' => 185,
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => collect(SupplierAudit::STATUSES)->map(static fn (string $status): array => [
                    'value' => $status,
                    'label' => StatusHelper::supplierAuditLabel($status),
                ])->values()->all(),
            ],
            [
                'field' => 'submitted_at',
                'headerName' => __('supplier_audit.fields.submitted_at'),
                'type' => 'datetime',
                'minWidth' => 180,
                'width' => 200,
                'sortable' => true,
                'filter' => 'date',
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'width' => 110,
                'minWidth' => 96,
                'sortable' => false,
                'filter' => false,
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
            ],
        ];
    }
}
