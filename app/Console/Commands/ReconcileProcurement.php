<?php

namespace App\Console\Commands;

use App\Models\PrItemAward;
use App\Models\Quotation;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\Negotiation\OfferVersionSnapshot;
use App\Support\Procurement\CustomsDocumentationProgressCalculator;
use App\Support\Procurement\ProcurementFeatures;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only Import-procurement integrity report used by the release and
 * rollback gates. Later missions add their own metrics; this command never
 * writes to the database.
 */
class ReconcileProcurement extends Command
{
    protected $signature = 'procurement:reconcile {--json : Emit machine-readable JSON}';

    protected $description = 'Report Import procurement release-gate metrics (read-only)';

    /** Quotation statuses a negotiation thread status may sit on (NegotiationStatus::forQuotation plus expiry/approval). */
    private const NEGOTIATION_STATUS_PAIRS = [
        'DRAFT' => [Quotation::STATUS_DRAFT],
        'SUBMITTED' => [Quotation::STATUS_SUBMITTED, Quotation::STATUS_ALL_UNAVAILABLE],
        'PENDING_APPROVAL' => [Quotation::STATUS_SUBMITTED],
        'COUNTERED' => [Quotation::STATUS_REVISION_REQUESTED],
        'AGREED' => [Quotation::STATUS_ACCEPTED],
        'REJECTED' => [Quotation::STATUS_REJECTED],
        'EXPIRED' => [Quotation::STATUS_SUBMITTED, Quotation::STATUS_ALL_UNAVAILABLE, Quotation::STATUS_REVISION_REQUESTED],
    ];

    private const NEGOTIATION_RELAY_STALE_SECONDS = 900;

    public function handle(): int
    {
        $metrics = [
            'po_generation_enabled' => ProcurementFeatures::poGenerationEnabled(),
            ...$this->logisticsMetrics(),
            ...$this->orderedQuantityMetrics(),
            ...$this->awardEligibilityMetrics(),
            ...$this->referenceSnapshotMetrics(),
            'po_document_status_drift_count' => $this->documentStatusDriftCount(),
            'inconsistent_feature_flags' => ProcurementFeatures::hasInconsistentFlags(),
            ...$this->negotiationMetrics(),
        ];

        if ($this->option('json')) {
            $this->line(json_encode([
                'generated_at' => BusinessTime::now()->toIso8601String(),
                'metrics' => $metrics,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->table(['Metric', 'Value'], collect($metrics)->map(
            fn ($value, string $metric) => [$metric, is_bool($value) ? ($value ? 'true' : 'false') : (is_array($value) ? implode(', ', $value) : (string) $value)]
        )->values()->all());

        return self::SUCCESS;
    }

    /**
     * (PO, doc type) pairs whose stored po_documents status differs from the
     * derived status; repaired by procurement:resync-document-status.
     */
    private function documentStatusDriftCount(): int
    {
        $calculator = app(CustomsDocumentationProgressCalculator::class);
        $drift = 0;

        ResyncPoDocumentStatus::shipmentTrackedPurchaseOrders()
            ->with(['documents', 'shipmentItems.shipment.documents'])
            ->chunkById(200, function ($purchaseOrders) use ($calculator, &$drift): void {
                foreach ($purchaseOrders as $po) {
                    $drift += count($calculator->documentStatusDrift($po));
                }
            });

        return $drift;
    }

    /**
     * Mission 04-R rollback gates (I-17, I-21): an M04-R code revert is only
     * safe while frozen_po_count = 0; selected-but-unassigned awards are
     * blocked by guard (b) while the write path is off.
     *
     * @return array<string, int>
     */
    private function orderedQuantityMetrics(): array
    {
        $frozenPoIds = [];
        $divergentPoIds = [];

        PrItemAward::query()
            ->whereNotNull('purchase_order_id')
            ->whereNotNull('ordered_amount')
            ->with('quotationItem.prItem')
            ->chunkById(500, function ($awards) use (&$frozenPoIds, &$divergentPoIds): void {
                foreach ($awards as $award) {
                    $frozenPoIds[$award->purchase_order_id] = true;
                    $item = $award->quotationItem;
                    $diverges = $item === null
                        || (int) $award->ordered_qty !== $item->fulfillment_quantity
                        || Money::compare($award->ordered_amount, $item->resolved_amount, 4) !== 0;
                    if ($diverges) {
                        $divergentPoIds[$award->purchase_order_id] = true;
                    }
                }
            });

        return [
            'frozen_po_count' => count($frozenPoIds),
            'divergent_frozen_po_count' => count($divergentPoIds),
            'unassigned_selected_award_count' => PrItemAward::query()
                ->whereNull('purchase_order_id')
                ->where(fn ($query) => $query->whereNotNull('ordered_qty')->orWhereNotNull('spec_accepted_at'))
                ->count(),
        ];
    }

    /**
     * An award that is not on a PO yet can only become one while its quotation
     * is award-eligible. Before quotation review refused awarded quotations, the
     * Purchasing page could reject or reopen them; this counts what is left.
     *
     * @return array<string, int>
     */
    private function awardEligibilityMetrics(): array
    {
        return [
            'unassigned_award_on_ineligible_quotation_count' => PrItemAward::query()
                ->whereNull('purchase_order_id')
                ->whereHas('quotation', fn ($query) => $query->withTrashed()->where(fn ($quotation) => $quotation
                    ->whereNotIn('status', Quotation::AWARD_ELIGIBLE_STATUSES)
                    ->orWhereNotNull('deleted_at')))
                ->count(),
        ];
    }

    /**
     * Mission 06B gate (I-19): from the earliest snapshot (the activation
     * point) every PO award must have a snapshot row. Earlier POs are "not
     * captured" by definition and never counted or backfilled.
     *
     * @return array<string, int|list<string>>
     */
    private function referenceSnapshotMetrics(): array
    {
        $activation = DB::table('award_reference_price_snapshots')->min('created_at');
        if ($activation === null) {
            return ['po_missing_reference_snapshot_after_activation' => 0, 'po_missing_reference_snapshot_numbers' => []];
        }

        $numbers = DB::table('purchase_orders as po')
            ->whereNull('po.deleted_at')
            ->where('po.created_at', '>=', $activation)
            ->whereExists(fn ($query) => $query->from('pr_item_awards as a')
                ->whereColumn('a.purchase_order_id', 'po.id')
                ->whereNotExists(fn ($snapshot) => $snapshot->from('award_reference_price_snapshots as s')
                    ->whereColumn('s.pr_item_award_id', 'a.id')))
            ->orderBy('po.id')
            ->pluck('po.po_number')
            ->all();

        return [
            'po_missing_reference_snapshot_after_activation' => count($numbers),
            'po_missing_reference_snapshot_numbers' => $numbers,
        ];
    }

    /**
     * Mission 02 / R1 gate (I-18). PRs are immutable after submit, so these
     * counts are meaningful over every PO, legacy included.
     *
     * @return array<string, int>
     */
    private function logisticsMetrics(): array
    {
        $linkedPrs = fn () => DB::table('po_quotations as pq')
            ->join('quotations as q', 'q.id', '=', 'pq.quotation_id')
            ->join('purchase_requisitions as pr', 'pr.id', '=', 'q.pr_id')
            ->whereColumn('pq.po_id', 'po.id');

        $submittedWithLogistics = DB::table('purchase_requisitions')
            ->whereNull('deleted_at')
            ->where('status', '<>', 'draft')
            ->whereNotNull('port_of_discharge')
            ->whereNotNull('incoterm')
            ->count();

        // Every linked PR carries logistics, yet the PO has no snapshot.
        $missingSnapshot = DB::table('purchase_orders as po')
            ->whereNull('po.deleted_at')
            ->whereNull('po.port_of_discharge')
            ->whereNull('po.incoterm')
            ->whereExists($linkedPrs())
            ->whereNotExists($linkedPrs()
                ->where(fn ($terms) => $terms->whereNull('pr.port_of_discharge')->orWhereNull('pr.incoterm')))
            ->count();

        // Linked PRs disagree (NULL counts as a distinct value).
        $mixed = DB::table('purchase_orders as po')
            ->whereNull('po.deleted_at')
            ->whereRaw("(SELECT COUNT(DISTINCT CONCAT(COALESCE(pr.port_of_discharge, '~'), '|', COALESCE(pr.incoterm, '~')))
                FROM po_quotations pq
                JOIN quotations q ON q.id = pq.quotation_id
                JOIN purchase_requisitions pr ON pr.id = q.pr_id
                WHERE pq.po_id = po.id) > 1")
            ->count();

        return [
            'submitted_pr_with_logistics_count' => $submittedWithLogistics,
            'po_missing_logistics_snapshot_count' => $missingSnapshot,
            'po_mixed_logistics_count' => $mixed,
        ];
    }

    /**
     * NEG-31: negotiation_threads.status and quotations.status are written together by one writer;
     * these counts must stay zero after `negotiations:baseline --execute`. Before the negotiation
     * migrations run, only `negotiation_tables_present = false` is reported.
     *
     * @return array<string, int|bool>
     */
    private function negotiationMetrics(): array
    {
        if (! Schema::hasTable('negotiation_threads')) {
            return ['negotiation_tables_present' => false];
        }

        $statusMismatch = 0;
        $threadRows = DB::table('negotiation_threads as t')
            ->join('quotations as q', 'q.id', '=', 't.quotation_id')
            ->whereNull('q.deleted_at')
            ->selectRaw('t.status as thread_status, q.status as quotation_status, COUNT(*) as aggregate')
            ->groupBy('t.status', 'q.status')
            ->get();
        foreach ($threadRows as $row) {
            if (! in_array($row->quotation_status, self::NEGOTIATION_STATUS_PAIRS[$row->thread_status] ?? [], true)) {
                $statusMismatch += (int) $row->aggregate;
            }
        }

        $withoutThread = DB::table('quotations as q')
            ->whereNull('q.deleted_at')
            ->where('q.status', '!=', Quotation::STATUS_DRAFT)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('negotiation_threads as t')->whereColumn('t.quotation_id', 'q.id'))
            ->count();

        $versionDrift = DB::table('negotiation_threads as t')
            ->leftJoinSub(
                DB::table('negotiation_offer_versions')->selectRaw('negotiation_thread_id, MAX(offer_version) as max_version')->groupBy('negotiation_thread_id'),
                'v',
                'v.negotiation_thread_id',
                '=',
                't.id',
            )
            ->whereRaw('t.current_offer_version <> COALESCE(v.max_version, 0)')
            ->count();

        // The newest SUPPLIER version is a snapshot of the quotation row; any difference means the
        // quotation was changed outside OfferVersionRecorder.
        $hashMismatch = 0;
        DB::table('negotiation_threads as t')
            ->join('quotations as q', 'q.id', '=', 't.quotation_id')
            ->whereNull('q.deleted_at')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('negotiation_offer_versions as v')->whereColumn('v.negotiation_thread_id', 't.id')->where('v.party', 'SUPPLIER'))
            ->select(['t.id', 't.quotation_id'])
            ->orderBy('t.id')
            ->chunkById(200, function ($threads) use (&$hashMismatch): void {
                $latest = DB::table('negotiation_offer_versions')
                    ->whereIn('negotiation_thread_id', $threads->pluck('id'))
                    ->where('party', 'SUPPLIER')
                    ->orderBy('offer_version')
                    ->get(['negotiation_thread_id', 'content_hash'])
                    ->groupBy('negotiation_thread_id')
                    ->map(fn ($versions) => $versions->last()->content_hash);
                $quotations = Quotation::query()
                    ->with(['items.prItem', 'exchange_rate'])
                    ->whereKey($threads->pluck('quotation_id'))
                    ->get()
                    ->keyBy('id');
                foreach ($threads as $thread) {
                    $quotation = $quotations->get($thread->quotation_id);
                    if ($quotation === null || ! hash_equals((string) $latest->get($thread->id), OfferVersionSnapshot::fromQuotation($quotation)->attributes['content_hash'])) {
                        $hashMismatch++;
                    }
                }
            }, 't.id', 'id');

        $staleRelays = DB::table('jobs')
            ->where('payload', 'like', '%RelayNegotiationEvent%')
            ->where('created_at', '<', BusinessTime::now()->getTimestamp() - self::NEGOTIATION_RELAY_STALE_SECONDS)
            ->count();

        return [
            'negotiation_tables_present' => true,
            'negotiation_thread_status_mismatch_count' => $statusMismatch,
            'negotiation_quotation_without_thread_count' => $withoutThread,
            'negotiation_offer_version_drift_count' => $versionDrift,
            'negotiation_supplier_hash_mismatch_count' => $hashMismatch,
            'negotiation_relay_jobs_stale_count' => $staleRelays,
        ];
    }
}
