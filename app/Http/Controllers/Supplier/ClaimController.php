<?php

namespace App\Http\Controllers\Supplier;

use App\Enums\MaterialClaimStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\BusinessRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\User;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\NotificationService;
use App\Services\Procurement\MaterialClaimStateEngine;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\NotificationCategory;
use App\Support\PortalPath;
use App\Support\Procurement\ClaimDraftBuilder;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ClaimController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function index(Request $request, UserPreferenceService $preferences)
    {
        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'supplier.claims', $request);
        $gridColumns = $this->gridColumnDefinitions();

        return view('supplier.claims.index', compact('pageSize', 'tableViewPayload', 'gridColumns'));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Supplier Material Claims.
     * STRICT ISOLATION: scoped to `material_claims.supplier_id = auth()->id()`.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request);

        $supplierId = (int) auth()->id();
        $query = MaterialClaim::query()
            ->with(['purchaseOrder:id,po_number,supplier_id'])
            ->where('material_claims.supplier_id', $supplierId);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap($supplierId),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('material_claims.created_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('material_claims.id');
            },
        );

        $response = GridResponse::fromPage(
            page: $page,
            rowMapper: function (MaterialClaim $claim) use ($request, $regionalFormatter): array {
                $detailUrl = PortalPath::routePath('supplier.claims.show', $claim, $request);
                $deadlineMeta = StatusHelper::claimDeadlineMeta($claim->deadline, $claim->status);
                $deadlineDate = $claim->deadline ? $regionalFormatter->date($claim->deadline, 'human') : '—';
                $deadlineTone = StatusHelper::toneFromBadge($deadlineMeta['class']);
                $needsResponse = (string) $claim->status === 'pending';

                return GridResponse::row(
                    id: (string) $claim->getRouteKey(),
                    cells: [
                        'claim_number' => GridCells::link($claim->claim_number, $detailUrl, $claim->claim_number),
                        'po_number' => GridCells::text($claim->purchaseOrder?->po_number, $claim->purchaseOrder?->po_number ?? '—'),
                        'created_at' => GridCells::date(
                            $claim->created_at ? BusinessTime::toBusiness($claim->created_at)->toDateString() : null,
                            $claim->created_at ? BusinessTime::format($claim->created_at, 'd M Y', false) : '—',
                        ),
                        'deadline' => GridCells::status(
                            raw: $claim->deadline?->toDateString(),
                            label: $deadlineDate.' · '.$deadlineMeta['label'],
                            tone: $deadlineTone,
                            tooltip: $deadlineMeta['description'],
                        ),
                        'status' => GridCells::status(
                            (string) $claim->status,
                            StatusHelper::claimLabel($claim->status),
                            StatusHelper::claimTone($claim->status),
                        ),
                    ],
                    actions: [
                        GridAction::make(
                            key: 'detail',
                            label: $needsResponse ? __('claims.copy.give_response') : __('common.actions.details'),
                            url: $detailUrl,
                            method: 'GET',
                            primary: true,
                            tone: 'primary',
                            icon: $needsResponse ? 'send' : 'eye',
                        ),
                    ],
                );
            },
        );

        PurchasingNavigation::rememberRowWindow('supplier.claims.index', $response->rows);

        return $response;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        $statusValues = ['pending', 'in_progress', 'responded', 'resolved', 'escalated', 'rejected', 'closed'];
        $statusOptions = array_map(
            static fn (string $st): array => ['value' => $st, 'label' => StatusHelper::claimLabel($st)],
            $statusValues,
        );

        return [
            [
                'field' => 'claim_number',
                'headerName' => __('claims.copy.claim_id'),
                'type' => 'link',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 170,
                'minWidth' => 140,
            ],
            [
                'field' => 'po_number',
                'headerName' => __('claims.copy.po_number'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 185,
                'minWidth' => 145,
            ],
            [
                'field' => 'created_at',
                'headerName' => __('claims.copy.date_submitted'),
                'type' => 'date',
                'filter' => 'date',
                'sortable' => true,
                'width' => 150,
                'minWidth' => 125,
            ],
            [
                'field' => 'deadline',
                'headerName' => __('claims.copy.response_deadline'),
                'type' => 'status',
                'filter' => 'date',
                'sortable' => true,
                'width' => 235,
                'minWidth' => 175,
            ],
            [
                'field' => 'status',
                'headerName' => __('claims.copy.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => $statusOptions,
                'sortable' => true,
                'width' => 150,
                'minWidth' => 125,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'sortable' => false,
                'filter' => false,
                'pinned' => 'right',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 155,
                'minWidth' => 130,
                'align' => 'right',
            ],
        ];
    }

    private function gridColumnMap(int $supplierId): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text(
                key: 'claim_number',
                dbColumn: 'material_claims.id',
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term) use ($supplierId): void {
                    GridEloquentFilters::applyClaimNumberSearch($q, $term, $supplierId);
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($supplierId): void {
                    GridEloquentFilters::applyClaimNumberFilter($q, $criterion, $supplierId);
                },
            ),
            GridColumn::text(
                key: 'po_number',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: false,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('purchaseOrder', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'purchase_orders.po_number', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'purchaseOrder', 'purchase_orders.po_number', $criterion);
                },
            ),
            GridColumn::datetime('created_at', 'material_claims.created_at', filterable: true, sortable: true),
            GridColumn::date('deadline', 'material_claims.deadline', filterable: true, sortable: true),
            GridColumn::enum(
                'status',
                'material_claims.status',
                ['pending', 'in_progress', 'responded', 'resolved', 'escalated', 'rejected', 'closed'],
                searchable: false,
                filterable: true,
                sortable: true,
            ),
        ]);
    }

    public function show($id)
    {
        $claim = MaterialClaim::with([
            'purchaseOrder',
            ...ClaimDraftBuilder::relations('inspection.'),
            'inspection.attachments',
        ])->findOrFail($id);

        if ($claim->supplier_id !== auth()->id()) {
            abort(403, __('claims.copy.access_denied'));
        }

        $materials = $claim->inspection ? ClaimDraftBuilder::materials($claim->inspection) : [];
        $recordNav = PurchasingNavigation::recordWindowNavigation('supplier.claims.index', 'supplier.claims.show', $claim->getRouteKey());

        return view('supplier.claims.show', compact('claim', 'materials', 'recordNav'));
    }

    public function respond(Request $request, $id)
    {
        $claimReference = MaterialClaim::findOrFail($id);

        if ((int) $claimReference->supplier_id !== (int) auth()->id()) {
            abort(403, __('claims.copy.access_denied'));
        }

        $request->validate([
            'supplier_response' => ['bail', 'required', 'string', MaterialClaim::fitsTextColumn()],
            'attachments.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf,xlsx,doc,docx|max:10240',
        ]);

        $staged = [];
        try {
            foreach ($request->file('attachments', []) as $file) {
                $path = 'attachments/claims/'.now()->format('Y/m').'/'.$file->hashName(); // biz-time:ignore storage path
                $staged[] = app(FileInspectionService::class)->storeUpload($file, 'claim', $path, 'attachments');
            }
            $claim = DB::transaction(function () use ($claimReference, $request, $staged) {
                $po = $claimReference->po_id
                    ? PurchaseOrder::whereKey($claimReference->po_id)->lockForUpdate()->first()
                    : null;
                QcInspection::withTrashed()->whereKey($claimReference->inspection_id)->lockForUpdate()->firstOrFail();
                $claim = MaterialClaim::whereKey($claimReference->id)->lockForUpdate()->firstOrFail();

                if ((int) $claim->supplier_id !== (int) auth()->id()) {
                    abort(403, __('claims.copy.access_denied'));
                }

                if (! in_array($claim->status, ['pending', 'escalated'], true)) {
                    throw new BusinessRuleException(__('claims.copy.this_claim_can_no_longer_accept_a_supplier_response'));
                }

                $claim = app(MaterialClaimStateEngine::class)->transition(
                    model: $claim,
                    target: MaterialClaimStatus::RESPONDED,
                    actor: auth()->user(),
                    metadata: [
                        'attributes' => [
                            'supplier_response' => $request->supplier_response,
                        ],
                    ]
                );
                foreach ($staged as $stored) {
                    $claim->attachments()->create([
                        'file_path' => $stored['file_path'],
                        'file_name' => $stored['file_name'],
                        'file_type' => $stored['file_type'],
                        'file_inspection_id' => $stored['file_inspection_id'],
                        'uploaded_by' => auth()->id(),
                    ]);
                }
                $po?->reconcileOperationalStatus();

                return $claim->fresh('purchaseOrder');
            });
        } catch (ValidationException $exception) {
            foreach ($staged as $stored) {
                Storage::disk('private')->delete($stored['file_path']);
            }
            throw $exception;
        } catch (\DomainException|\InvalidArgumentException|BusinessRuleViolation $exception) {
            foreach ($staged as $stored) {
                Storage::disk('private')->delete($stored['file_path']);
            }
            if ($request->expectsJson()) {
                throw ValidationException::withMessages(['attachments' => $exception->getMessage()]);
            }

            return back()->withInput()->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            foreach ($staged as $stored) {
                Storage::disk('private')->delete($stored['file_path']);
            }
            report($exception);
            $errorMessage = __('shipments.copy.an_unexpected_error_occurred_while_uploading_the_document_please_try_again');

            if ($request->expectsJson()) {
                return response()->json(['message' => $errorMessage], 500);
            }

            return back()->withInput()->with('error', $errorMessage);
        }

        // Notify purchasing
        $purchasingUsers = User::where('role', 'purchasing')->where('is_active', true)->get();
        $this->notifications->send(
            $purchasingUsers,
            'claim.responded',
            "claim.responded:{$claim->id}",
            'claims.copy.claim_response_accepted',
            'claims.notify.responded_body',
            route('purchasing.claims.show', $claim, absolute: false),
            'reply text-primary',
            [
                'category' => NotificationCategory::OTHER,
                'claim_id' => $claim->id,
                'inspection_id' => $claim->inspection_id,
                'po_id' => $claim->po_id,
                'po_number' => $claim->purchaseOrder->po_number,
            ],
            ['po' => $claim->purchaseOrder->po_number],
        );

        if ($request->expectsJson()) {
            $request->session()->flash('success', __('claims.copy.response_successfully_sent'));

            return response()->json(['redirect' => route('supplier.claims.show', $claim)]);
        }

        return redirect()->route('supplier.claims.show', $claim)->with('success', __('claims.copy.response_successfully_sent'));
    }
}
