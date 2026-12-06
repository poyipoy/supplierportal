<?php

namespace App\Http\Controllers\Purchasing;

use App\Enums\MaterialClaimStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\BusinessRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\Procurement\MaterialClaimStateEngine;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\NotificationCategory;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use App\Support\Ui\RowAction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;

class MaterialClaimController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function index()
    {
        // Counts for tab badges
        $actionCount = PurchaseOrder::where('status', 'claim_needed')
            ->whereDoesntHave('materialClaims', function ($q) {
                $q->whereIn('status', ['pending', 'responded', 'escalated']);
            })->count();

        $historyCount = MaterialClaim::count();

        return view('purchasing.claims.index', compact('actionCount', 'historyCount'));
    }

    public function dataActionNeeded(Request $request)
    {
        $query = PurchaseOrder::with([
            'supplier:id,name',
            // PUR-08: has_any_claim counts soft-deleted claims, matching claims.store.
            'qcInspections' => fn ($query) => $query
                ->withExists(['materialClaims as has_any_claim' => fn ($claims) => $claims->withTrashed()])
                ->orderByDesc('inspected_at')
                ->orderByDesc('id'),
        ])
            ->where('status', 'claim_needed')
            ->whereDoesntHave('materialClaims', function ($q) {
                $q->whereIn('status', ['pending', 'responded', 'escalated']);
            });

        return DataTables::eloquent($query)
            ->addColumn('po_number_display', fn ($po) => $po->po_number)
            ->addColumn('supplier_name', fn ($po) => $po->supplier->name ?? '-')
            ->addColumn('inspection_date', fn ($po) => $po->qcInspections->first()?->inspected_at ? BusinessTime::format($po->qcInspections->first()->inspected_at, 'd M Y', false) : '-')
            ->addColumn('status_badge', fn ($po) => StatusHelper::badge(
                StatusHelper::poBadge($po->status),
                StatusHelper::poLabel($po->status)
            ))
            ->addColumn('action', function ($po) {
                // The claim target is the latest NG inspection without any claim.
                $target = $po->qcInspections->first(fn ($inspection) => $inspection->status === 'ng' && ! $inspection->has_any_claim);
                if ($target) {
                    return RowAction::link(
                        PurchasingNavigation::toRoute('purchasing.claims.create', $target),
                        'Create Claim',
                        'danger',
                        $po->po_number
                    );
                }

                return '-';
            })
            ->rawColumns(['status_badge', 'action'])
            ->only(['id', 'po_number_display', 'supplier_name', 'inspection_date', 'status_badge', 'action'])
            ->make(true);
    }

    public function dataHistory(Request $request, RegionalDisplayFormatter $regionalFormatter)
    {
        $query = MaterialClaim::with(['purchaseOrder:id,po_number,supplier_id', 'purchaseOrder.supplier:id,name', 'inspection']);

        $payload = DataTables::eloquent($query)
            ->defaultOrder(fn ($query) => $query->orderBy('material_claims.created_at', 'desc'))
            ->setRowId(fn (MaterialClaim $c): string => $c->getRouteKey())
            ->addColumn('claim_id', fn ($c) => $c->claim_number)
            ->addColumn('po_number', fn ($c) => $c->purchaseOrder->po_number ?? '-')
            ->addColumn('supplier_name', fn ($c) => $c->purchaseOrder->supplier->name ?? '-')
            ->addColumn('created_date', fn ($c) => BusinessTime::format($c->created_at, 'd M Y', false))
            ->addColumn('deadline_display', function ($c) use ($regionalFormatter) {
                $meta = StatusHelper::claimDeadlineMeta($c->deadline, $c->status);
                $date = $c->deadline ? $regionalFormatter->date($c->deadline, 'human') : '-';

                return '<div class="tw:flex tw:flex-col tw:items-start tw:gap-1">'
                    .'<span>'.e($date).'</span>'
                    .StatusHelper::badgeWithTooltip($meta['class'], $meta['label'], $meta['description'])
                    .'</div>';
            })
            ->addColumn('status_badge', function ($c) {
                return StatusHelper::badge(
                    StatusHelper::claimBadge($c->status),
                    StatusHelper::claimLabel($c->status)
                );
            })
            ->addColumn('action', fn ($c) => RowAction::detail(PurchasingNavigation::toRoute('purchasing.claims.show', $c), $c->claim_number))
            ->rawColumns(['deadline_display', 'status_badge', 'action'])
            ->only(['DT_RowId', 'id', 'claim_id', 'po_number', 'supplier_name', 'created_date', 'deadline_display', 'status_badge', 'action'])
            ->toArray();

        PurchasingNavigation::rememberRecordWindowFromDataTable('purchasing.claims.index', $payload, $request);

        return response()->json($payload);
    }

    public function create($inspection_id)
    {
        $inspection = QcInspection::with(['purchaseOrder.supplier', 'items.prItem', 'attachments'])
            ->findOrFail($inspection_id);

        if ($inspection->status !== 'ng') {
            return redirect(PurchasingNavigation::backUrl('purchasing.claims.index'))->with('error', __('claims.copy.this_inspection_is_not_ng_and_does_not_require_a_claim'));
        }

        // One inspection has one claim lifecycle, including resolved history.
        if (MaterialClaim::withTrashed()->where('inspection_id', $inspection_id)->exists()) {
            return redirect(PurchasingNavigation::backUrl('purchasing.claims.index'))->with('error', __('claims.copy.a_claim_has_already_been_created_for_this_inspection'));
        }

        return view('purchasing.claims.create', compact('inspection'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'inspection_id' => 'required|exists:qc_inspections,id',
            'description' => 'required|string',
            'resolution_expected' => 'required|string',
            'deadline' => 'required|date|after:today',
        ]);

        $inspectionReference = QcInspection::findOrFail($request->inspection_id);
        [$claim, $inspection] = DB::transaction(function () use ($request, $inspectionReference) {
            $po = PurchaseOrder::whereKey($inspectionReference->po_id)->lockForUpdate()->firstOrFail();
            $inspection = QcInspection::whereKey($inspectionReference->id)
                ->where('po_id', $po->id)->lockForUpdate()->firstOrFail();
            $inspection->setRelation('purchaseOrder', $po->load('supplier'));

            if ($inspection->status !== 'ng') {
                throw ValidationException::withMessages([
                    'inspection_id' => __('claims.copy.only_ng_inspections_can_be_claimed'),
                ]);
            }

            if (! $inspection->purchaseOrder) {
                throw ValidationException::withMessages([
                    'inspection_id' => __('claims.copy.inspection_po_was_not_found'),
                ]);
            }

            if (MaterialClaim::withTrashed()->where('inspection_id', $inspection->id)
                ->orderBy('id')->lockForUpdate()->get()->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'inspection_id' => __('claims.copy.a_claim_already_exists_for_this_inspection_including_resolved_history'),
                ]);
            }

            $claim = MaterialClaim::create([
                'inspection_id' => $inspection->id,
                'po_id' => $inspection->po_id,
                'submitted_by' => auth()->id(),
                'supplier_id' => $inspection->purchaseOrder->supplier_id,
                'status' => 'pending',
                'description' => $request->description,
                'resolution_expected' => $request->resolution_expected,
                'deadline' => $request->deadline,
            ]);

            $po->reconcileOperationalStatus();

            return [$claim, $inspection];
        });

        // Notify the supplier.
        $supplierUser = $inspection->purchaseOrder->supplier;
        if ($supplierUser) {
            $this->notifications->send(
                $supplierUser,
                'claim.created',
                "claim.created:{$claim->id}",
                'claims.copy.new_material_claim',
                'claims.notify.created_body',
                route('supplier.claims.show', $claim, absolute: false),
                'octagon-alert text-danger',
                [
                    'category' => NotificationCategory::OTHER,
                    'claim_id' => $claim->id,
                    'inspection_id' => $claim->inspection_id,
                    'po_id' => $claim->po_id,
                    'po_number' => $inspection->purchaseOrder->po_number,
                ],
                replace: ['po' => $inspection->purchaseOrder->po_number],
                localizedReplace: ['deadline' => '@date:'.Carbon::parse($claim->deadline)->toDateString()],
            );
        }

        $showParameters = [$claim];
        if (PurchasingNavigation::isSafeUrl($request->input('return_url'))) {
            $showParameters['return_url'] = $request->input('return_url');
        }

        return redirect()->route('purchasing.claims.show', $showParameters)->with('success', __('claims.copy.claim_successfully_sent_to_the_supplier'));
    }

    public function show($id)
    {
        $claim = MaterialClaim::with([
            'purchaseOrder.supplier',
            'inspection.items.prItem',
            'inspection.attachments',
            'submitter',
        ])->findOrFail($id);

        $recordNav = PurchasingNavigation::recordWindowNavigation(
            'purchasing.claims.index',
            'purchasing.claims.show',
            $claim->getRouteKey(),
        );

        return view('purchasing.claims.show', compact('claim', 'recordNav'));
    }

    public function resolve($id)
    {
        $claimReference = MaterialClaim::findOrFail($id);

        try {
            $claim = DB::transaction(function () use ($claimReference) {
                $po = $claimReference->po_id
                    ? PurchaseOrder::whereKey($claimReference->po_id)->lockForUpdate()->first()
                    : null;
                QcInspection::withTrashed()->whereKey($claimReference->inspection_id)->lockForUpdate()->firstOrFail();
                $claim = MaterialClaim::whereKey($claimReference->id)->lockForUpdate()->firstOrFail();

                if ($claim->status !== 'responded') {
                    throw new BusinessRuleException(__('claims.copy.only_responded_claims_can_be_resolved'));
                }

                $claim = app(MaterialClaimStateEngine::class)->transition(
                    model: $claim,
                    target: MaterialClaimStatus::RESOLVED,
                    actor: auth()->user()
                );
                $po?->reconcileOperationalStatus();

                return $claim->fresh('purchaseOrder');
            });
        } catch (\DomainException|BusinessRuleViolation $exception) {
            return back()->with('error', $exception->getMessage());
        }

        // Notify supplier: claim completed
        /** @var User $supplierUser */
        $supplierUser = User::find($claim->supplier_id);
        if ($supplierUser) {
            $this->notifications->send(
                $supplierUser,
                'claim.resolved',
                "claim.resolved:{$claim->id}",
                'claims.copy.material_claim_completed',
                'claims.notify.resolved_body',
                route('supplier.claims.show', $claim, absolute: false),
                'check-circle text-success',
                [
                    'category' => NotificationCategory::OTHER,
                    'claim_id' => $claim->id,
                    'inspection_id' => $claim->inspection_id,
                    'po_id' => $claim->po_id,
                    'po_number' => $claim->purchaseOrder->po_number ?? null,
                ],
                ['po' => $claim->purchaseOrder->po_number ?? '-'],
            );
        }

        return back()->with('success', __('claims.copy.claim_has_been_marked_completed'));
    }
}
