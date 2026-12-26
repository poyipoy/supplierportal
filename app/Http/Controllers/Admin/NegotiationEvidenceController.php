<?php

namespace App\Http\Controllers\Admin;

use App\Enums\NegotiationStatus;
use App\Http\Controllers\Controller;
use App\Models\NegotiationThread;
use App\Support\BusinessTime;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\Procurement\SealedOffers;
use App\Support\StatusHelper;
use Illuminate\Http\Request;

class NegotiationEvidenceController extends Controller
{
    public function index(Request $request)
    {
        $statuses = array_map(fn (NegotiationStatus $status) => [
            'value' => $status->value, 'label' => StatusHelper::negotiationLabel($status),
        ], NegotiationStatus::cases());
        $columns = [
            ['field' => 'pr_number', 'headerName' => __('purchasing.copy.pr_number'), 'type' => 'text', 'sortable' => true, 'filter' => 'text', 'width' => 220],
            ['field' => 'supplier_name', 'headerName' => __('purchasing.copy.supplier'), 'type' => 'text', 'sortable' => true, 'filter' => 'text', 'flex' => 1],
            ['field' => 'status', 'headerName' => __('common.fields.status'), 'type' => 'status', 'sortable' => true, 'filter' => 'select', 'filterOptions' => $statuses, 'width' => 180],
            ['field' => 'offer_version', 'headerName' => __('negotiation_workspace.summary.offer_version'), 'type' => 'number', 'sortable' => true, 'filter' => 'number', 'width' => 125],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'width' => 140],
        ];

        return view('admin.negotiations.index', [
            'columns' => $columns,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'admin.negotiations', $request),
        ]);
    }

    public function gridData(Request $request): GridResponse
    {
        $today = BusinessTime::today()->toDateString();
        // Sealed offers show as submitted: EXPIRED would reveal their validity date.
        $sealed = SealedOffers::sealedSql('negotiation_threads.pr_id');
        $statuses = NegotiationThread::query()->select('id')
            ->selectRaw("CASE WHEN {$sealed} THEN 'SUBMITTED' WHEN (status IN ('SUBMITTED','PENDING_APPROVAL') AND validity_until < ?) OR (status = 'COUNTERED' AND response_due_date < ?) THEN 'EXPIRED' ELSE status END effective_status", [$today, $today])
            ->selectRaw("CASE WHEN {$sealed} THEN NULL ELSE current_offer_version END AS visible_offer_version");
        $query = NegotiationThread::query()
            ->joinSub($statuses, 'neg_state', 'neg_state.id', '=', 'negotiation_threads.id')
            ->leftJoin('purchase_requisitions as pr', 'pr.id', '=', 'negotiation_threads.pr_id')
            ->join('users as supplier', 'supplier.id', '=', 'negotiation_threads.supplier_id')
            ->select(['negotiation_threads.*', 'pr.pr_number', 'supplier.name as supplier_name', 'neg_state.effective_status', 'neg_state.visible_offer_version'])
            ->selectRaw("{$sealed} AS offers_sealed");
        $page = GridQueryApplier::apply($query, GridRequest::fromHttpRequest($request), GridColumnMap::make([
            GridColumn::text('pr_number', 'pr.pr_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text('supplier_name', 'supplier.name', sortable: true, filterable: true, searchable: true),
            GridColumn::enum('status', 'neg_state.effective_status', NegotiationStatus::cases(), sortable: true, filterable: true),
            GridColumn::number('offer_version', 'neg_state.visible_offer_version', sortable: true, filterable: true),
        ]), defaultOrder: fn ($q) => $q->orderByDesc('negotiation_threads.updated_at'),
            tieBreaker: fn ($q) => $q->orderByDesc('negotiation_threads.id'));

        return GridResponse::fromPage($page, fn ($thread) => GridResponse::row(
            (string) $thread->getRouteKey(),
            [
                'pr_number' => GridCells::text($thread->pr_number),
                'supplier_name' => GridCells::text($thread->supplier_name),
                'status' => GridCells::status($thread->effective_status, StatusHelper::negotiationLabel($thread->effective_status), StatusHelper::negotiationTone($thread->effective_status)),
                'offer_version' => $thread->offers_sealed
                    ? GridCells::text(null, __('purchasing.sealed.status'))
                    : GridCells::number($thread->current_offer_version, 'v'.$thread->current_offer_version, 0),
            ],
            $thread->offers_sealed ? [] : [GridAction::make('evidence', __('negotiation.evidence'), route('negotiations.evidence.store', $thread, absolute: false), method: 'POST', primary: true, icon: 'file-check')],
        ));
    }
}
