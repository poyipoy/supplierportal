<?php

namespace Tests\Feature\Finance;

use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\SupplierBankAccount;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\PrItemAwardService;
use App\Support\Grid\TableViewRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Wave2BBulkGridEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $admin;

    private User $purchasing;

    private User $accounting;

    private User $localSupplier;

    private User $importSupplier;

    private ExchangeRate $usdRate;

    private ExchangeRate $jpyRate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->accounting = User::factory()->create(['role' => 'accounting', 'is_active' => true]);

        $this->localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Local Supplier A']);
        SupplierScope::where('supplier_id', $this->localSupplier->id)->delete();
        SupplierScope::firstOrCreate(['supplier_id' => $this->localSupplier->id, 'scope' => 'local']);
        Supplier::create(['user_id' => $this->localSupplier->id, 'company_name' => 'PT Baja Lokal']);
        SupplierBankAccount::create([
            'supplier_id' => $this->localSupplier->id,
            'bank_name' => 'BCA',
            'account_number' => '888111222',
            'account_holder_name' => 'PT Baja Lokal',
            'status' => SupplierBankAccount::STATUS_VERIFIED,
            'activated_at' => now(),
        ]);

        $this->importSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Import Steel Co']);
        SupplierScope::firstOrCreate(['supplier_id' => $this->importSupplier->id, 'scope' => 'import']);

        $this->usdRate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => now()->subDay(),
            'created_by' => $this->purchasing->id,
        ]);
        $this->jpyRate = ExchangeRate::create([
            'currency' => ExchangeRate::CURRENCY_JPY,
            'rate_to_idr' => 110,
            'valid_from' => now()->subDay(),
            'created_by' => $this->purchasing->id,
        ]);
    }

    public function test_all_wave2b_endpoints_enforce_auth_rbac_and_no_store_headers(): void
    {
        $finalBatch = PaymentBatch::create([
            'batch_number' => 'DRP-RBAC-001',
            'batch_type' => PaymentBatch::TYPE_GA,
            'status' => PaymentBatch::STATUS_FINALIZED,
            'total_subtotal' => '100000.00',
            'total_bank_fee' => '0.00',
            'total_net_amount' => '100000.00',
            'created_by' => $this->finance->id,
            'finalized_at' => now(),
            'finalized_by' => $this->finance->id,
        ]);

        $financeGridUrls = [
            route('finance.drp.supplier.candidates.grid-data'),
            route('finance.drp.supplier.batches.grid-data'),
            route('finance.drp.ga.candidates.grid-data'),
            route('finance.drp.ga.batches.grid-data'),
            route('finance.drp.paid.grid-data'),
        ];

        $modalUrl = route('finance.drp.paid.mark-paid-modal', $finalBatch);
        $consolidateUrl = route('purchasing.purchase-orders.consolidate-awards.grid-data');

        // Unauthenticated checks first (before any actingAs mutates the session guard)
        foreach ($financeGridUrls as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        $this->get($modalUrl)->assertRedirect(route('login'));
        $this->getJson($consolidateUrl)->assertUnauthorized();

        foreach ($financeGridUrls as $url) {
            $this->actingAs($this->localSupplier)->getJson($url)->assertForbidden();
            $this->actingAs($this->purchasing)->getJson($url)->assertForbidden();
            $this->actingAs($this->accounting)->getJson($url)->assertForbidden();

            $resFinance = $this->actingAs($this->finance)->getJson($url)->assertOk();
            $this->assertNoStoreHeader($resFinance->headers->get('Cache-Control'));

            $resAdmin = $this->actingAs($this->admin)->getJson($url)->assertOk();
            $this->assertNoStoreHeader($resAdmin->headers->get('Cache-Control'));
        }

        // Mark Paid Modal fragment endpoint
        $this->actingAs($this->localSupplier)->get($modalUrl)->assertForbidden();
        $this->actingAs($this->purchasing)->get($modalUrl)->assertForbidden();
        $modalRes = $this->actingAs($this->finance)->get($modalUrl)->assertOk();
        $this->assertNoStoreHeader($modalRes->headers->get('Cache-Control'));
        $modalRes->assertSee('id="markPaidModal-'.$finalBatch->getRouteKey().'"', false);
        $modalRes->assertSee('modal-dialog-scrollable', false);
        $modalRes->assertSee('md:grid-cols-2', false);

        // Raw numeric batch ID -> 404
        $this->actingAs($this->finance)->get('/finance/drp-paid/'.$finalBatch->id.'/mark-paid-modal')->assertNotFound();

        // Consolidate awards grid-data (purchasing-only)
        $this->actingAs($this->finance)->getJson($consolidateUrl)->assertForbidden();
        $this->actingAs($this->importSupplier)->getJson($consolidateUrl)->assertForbidden();
        $this->actingAs($this->admin)->getJson($consolidateUrl)->assertForbidden();
        $consolidateRes = $this->actingAs($this->purchasing)->getJson($consolidateUrl)->assertOk();
        $this->assertNoStoreHeader($consolidateRes->headers->get('Cache-Control'));
    }

    public function test_drp_supplier_candidates_and_batches_enforce_hashids_escape_like_bcmath_totals_and_multi_sort(): void
    {
        $invLiteral = $this->createSupplierCandidateInvoice('INV-100%_LITERAL', '1000000.50', '110000.05', '2026-10-10');
        $invOther = $this->createSupplierCandidateInvoice('INV-1000-OTHER', '2500000.25', '275000.00', '2026-10-15');

        // Raw numeric supplier_id rejected with 404
        $this->actingAs($this->finance)
            ->getJson(route('finance.drp.supplier.candidates.grid-data', ['supplier_id' => (string) $this->localSupplier->id]))
            ->assertNotFound();

        // ESCAPE '!' literal % and _ matching
        $escapeRes = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.supplier.candidates.grid-data', ['search' => '100%_LIT']))
            ->assertOk();
        $this->assertCount(1, $escapeRes->json('data'));
        $this->assertSame($invLiteral->getRouteKey(), $escapeRes->json('data.0.id'));
        $this->assertZeroRawHtml($escapeRes->json('data'));

        // Exact server-authoritative BCMath pinned totals across filtered rows + max:3 multi-sort clamping
        $fullRes = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.supplier.candidates.grid-data', [
                'supplier_id' => $this->localSupplier->hash,
                'sort' => [
                    ['col' => 'due_date', 'dir' => 'asc'],
                    ['col' => 'dpp_amount', 'dir' => 'desc'],
                    ['col' => 'invoice_number', 'dir' => 'asc'],
                    ['col' => 'ppn_amount', 'dir' => 'desc'],
                ],
            ]))
            ->assertOk();

        $this->assertCount(3, $fullRes->json('meta.sort'));
        $this->assertSame('3500000.75', $fullRes->json('totals.dpp_amount.raw'));
        $this->assertSame('385000.05', $fullRes->json('totals.ppn_amount.raw'));
        $this->assertSame('3885000.80', $fullRes->json('totals.total_payment.raw'));

        // Hashid bulk batch creation works end-to-end
        $this->actingAs($this->finance)
            ->post(route('finance.drp.supplier.create'), [
                'invoice_ids' => [$invLiteral->getRouteKey(), $invOther->getRouteKey()],
                'notes' => 'Created via Hashid AG Grid',
            ])
            ->assertRedirect();

        $createdBatch = PaymentBatch::where('batch_type', PaymentBatch::TYPE_SUPPLIER)->latest('id')->first();
        $this->assertNotNull($createdBatch);

        $cancelledBatch = PaymentBatch::create([
            'batch_number' => 'DRP-SUP-CANCEL-1',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_CANCELLED,
            'total_subtotal' => '500000.00',
            'total_bank_fee' => '2500.00',
            'total_net_amount' => '497500.00',
            'created_by' => $this->finance->id,
        ]);

        // Supplier batches grid-data: CANCELLED batch is non-selectable, active batch is selectable, totals exact BCMath
        $batchRes = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.supplier.batches.grid-data'))
            ->assertOk();
        $this->assertZeroRawHtml($batchRes->json('data'));

        $rowsById = collect($batchRes->json('data'))->keyBy('id');
        $this->assertTrue($rowsById->get($createdBatch->getRouteKey())['meta']['selectable']);
        $this->assertFalse($rowsById->get($cancelledBatch->getRouteKey())['meta']['selectable']);
        $this->assertNotEmpty($rowsById->get($createdBatch->getRouteKey())['meta']['smart_panel_url']);

        // Export transfer rejects raw numeric batch_ids with 422
        $this->actingAs($this->finance)
            ->postJson(route('finance.drp.export-transfer'), ['batch_ids' => [(string) $createdBatch->id]])
            ->assertUnprocessable();
    }

    public function test_drp_ga_candidates_and_batches_support_hashids_and_bcmath_totals(): void
    {
        $gaUser = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $employee = Employee::create([
            'name' => 'Siti Aminah',
            'department' => 'Operations',
            'bank_name' => 'BCA',
            'account_number' => '111222333',
            'account_holder_name' => 'Siti Aminah',
            'is_active' => true,
        ]);

        $claim1 = GaClaim::create([
            'claim_number' => 'CLM-50%_EXACT',
            'employee_id' => $employee->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-10-01',
            'amount' => '125000.50',
            'status' => GaClaim::STATUS_READY_TO_PAY,
            'ready_to_pay_at' => now()->subHours(2),
            'submitted_by' => $gaUser->id,
            'submitted_at' => now()->subDay(),
            'description' => 'Claim 1',
            'approved_bank_snapshot' => $employee->bankDetails(),
            'approved_bank_hash' => $employee->bankFingerprint(),
        ]);
        $claim2 = GaClaim::create([
            'claim_number' => 'CLM-500-OTHER',
            'employee_id' => $employee->id,
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-10-02',
            'amount' => '374999.50',
            'status' => GaClaim::STATUS_READY_TO_PAY,
            'ready_to_pay_at' => now()->subHour(),
            'submitted_by' => $gaUser->id,
            'submitted_at' => now()->subDay(),
            'description' => 'Claim 2',
            'approved_bank_snapshot' => $employee->bankDetails(),
            'approved_bank_hash' => $employee->bankFingerprint(),
        ]);

        // ESCAPE '!' literal % search
        $escapeRes = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.ga.candidates.grid-data', ['q' => '50%_EX']))
            ->assertOk();
        $this->assertCount(1, $escapeRes->json('data'));
        $this->assertSame($claim1->getRouteKey(), $escapeRes->json('data.0.id'));

        // Exact BCMath total across both eligible GA claims
        $allRes = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.ga.candidates.grid-data'))
            ->assertOk();
        $this->assertSame('500000.00', $allRes->json('totals.amount.raw'));
        $this->assertZeroRawHtml($allRes->json('data'));

        // Create GA batch via Hashid claim_ids[]
        $this->actingAs($this->finance)
            ->post(route('finance.drp.ga.create'), [
                'claim_ids' => [$claim1->getRouteKey(), $claim2->getRouteKey()],
                'notes' => 'GA Hashid Batch',
            ])
            ->assertRedirect();

        $draftGaBatch = PaymentBatch::where('batch_type', PaymentBatch::TYPE_GA)->latest('id')->first();
        $this->assertNotNull($draftGaBatch);

        $finalGaBatch = PaymentBatch::create([
            'batch_number' => 'DRP-GA-FIN-9',
            'batch_type' => PaymentBatch::TYPE_GA,
            'status' => PaymentBatch::STATUS_FINALIZED,
            'total_subtotal' => '200000.00',
            'total_bank_fee' => '0.00',
            'total_net_amount' => '200000.00',
            'created_by' => $this->finance->id,
            'finalized_at' => now(),
            'finalized_by' => $this->finance->id,
        ]);

        // GA batches grid: DRAFT is NOT selectable for transfer export, FINALIZED IS selectable
        $gaBatchRes = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.ga.batches.grid-data'))
            ->assertOk();
        $rows = collect($gaBatchRes->json('data'))->keyBy('id');
        $this->assertFalse($rows->get($draftGaBatch->getRouteKey())['meta']['selectable']);
        $this->assertTrue($rows->get($finalGaBatch->getRouteKey())['meta']['selectable']);
        $this->assertSame('700000.00', $gaBatchRes->json('totals.total_subtotal.raw'));
    }

    public function test_drp_paid_grid_and_mark_paid_modal_enforce_eligibility_and_bcmath_totals(): void
    {
        $draftBatch = PaymentBatch::create([
            'batch_number' => 'DRP-PAID-DRAFT',
            'batch_type' => PaymentBatch::TYPE_GA,
            'status' => PaymentBatch::STATUS_DRAFT,
            'total_subtotal' => '150000.00',
            'total_bank_fee' => '0.00',
            'total_net_amount' => '150000.00',
            'created_by' => $this->finance->id,
        ]);
        $finalBatch = PaymentBatch::create([
            'batch_number' => 'DRP-PAID-FINAL',
            'batch_type' => PaymentBatch::TYPE_GA,
            'status' => PaymentBatch::STATUS_FINALIZED,
            'total_subtotal' => '350000.25',
            'total_bank_fee' => '0.00',
            'total_net_amount' => '350000.25',
            'created_by' => $this->finance->id,
            'finalized_at' => now(),
            'finalized_by' => $this->finance->id,
        ]);

        $res = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.paid.grid-data', ['tab' => 'unpaid']))
            ->assertOk();
        $this->assertZeroRawHtml($res->json('data'));
        $this->assertSame('500000.25', $res->json('totals.total_net_amount.raw'));

        $rows = collect($res->json('data'))->keyBy('id');
        $this->assertFalse($rows->get($draftBatch->getRouteKey())['meta']['selectable']);
        $this->assertNull($rows->get($draftBatch->getRouteKey())['meta']['mark_paid_modal_url']);
        $this->assertTrue($rows->get($finalBatch->getRouteKey())['meta']['selectable']);
        $this->assertNotNull($rows->get($finalBatch->getRouteKey())['meta']['mark_paid_modal_url']);

        // DRAFT batch returns 422 on mark-paid-modal; FINALIZED returns 200
        $this->actingAs($this->finance)
            ->get(route('finance.drp.paid.mark-paid-modal', $draftBatch))
            ->assertUnprocessable();
        $this->actingAs($this->finance)
            ->get(route('finance.drp.paid.mark-paid-modal', $finalBatch))
            ->assertOk()
            ->assertSee('DRP-PAID-FINAL');
    }

    public function test_consolidate_awards_grid_mixed_currency_totals_and_hashid_po_creation(): void
    {
        $awardUsd1 = $this->createAward('REQ/10/2026/001', 'Steel Plate 100%_A', 'USD', $this->usdRate, 10, 2.50);
        $awardUsd2 = $this->createAward('REQ/10/2026/002', 'Steel Bar B', 'USD', $this->usdRate, 15, 3.00);
        $awardJpy = $this->createAward('REQ/10/2026/003', 'Alloy Coil C', ExchangeRate::CURRENCY_JPY, $this->jpyRate, 20, 4.00);

        // Raw numeric supplier_id -> 404
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.consolidate-awards.grid-data', ['supplier_id' => (string) $this->importSupplier->id]))
            ->assertNotFound();

        // Mixed currencies -> weight summed with BCMath, amount marked unavailable ("Mixed currencies")
        $mixedRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.consolidate-awards.grid-data'))
            ->assertOk();
        $this->assertZeroRawHtml($mixedRes->json('data'));
        $this->assertSame('detail', $mixedRes->json('data.0.actions.0.key'));
        $this->assertSame($mixedRes->json('data.0.cells.pr_number.href'), $mixedRes->json('data.0.actions.0.url'));
        $this->assertTrue($mixedRes->json('totals.amount.unavailable'));
        $this->assertNull($mixedRes->json('totals.amount.raw'));
        $this->assertSame(__('table.totals.mixed_currencies'), $mixedRes->json('totals.amount.formatted'));

        // Single currency filter -> exact BCMath amount total
        $usdRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.consolidate-awards.grid-data', ['currency' => 'USD']))
            ->assertOk();
        $this->assertCount(2, $usdRes->json('data'));
        $this->assertFalse($usdRes->json('totals.amount.unavailable'));
        $this->assertSame('USD', $usdRes->json('totals.amount.currency'));
        $this->assertSame('70.00', $usdRes->json('totals.amount.raw'));

        // ESCAPE '!' literal % search
        $escapeRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.consolidate-awards.grid-data', ['search' => '100%_A']))
            ->assertOk();
        $this->assertCount(1, $escapeRes->json('data'));
        $this->assertSame($awardUsd1->getRouteKey(), $escapeRes->json('data.0.id'));

        // Hashid award_ids[] bulk PO creation works end-to-end
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.purchase-orders.consolidate-awards.store'), [
                'award_ids' => [$awardUsd1->getRouteKey(), $awardUsd2->getRouteKey()],
                'estimated_arrival' => now()->addDays(14)->toDateString(),
                'port_of_discharge' => 'TANJUNG_PRIOK',
                'confirm_port_of_discharge' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $po = PurchaseOrder::sole();
        $this->assertSame($po->id, $awardUsd1->fresh()->purchase_order_id);
        $this->assertSame($po->id, $awardUsd2->fresh()->purchase_order_id);
        $this->assertNull($awardJpy->fresh()->purchase_order_id);
    }

    public function test_table_view_registry_enforces_wave2b_table_key_access_and_supplier_denial(): void
    {
        $financeKeys = [
            'finance.drp.supplier_candidates',
            'finance.drp.supplier_batches',
            'finance.drp.ga_candidates',
            'finance.drp.ga_batches',
            'finance.drp.paid',
        ];

        foreach ($financeKeys as $key) {
            $this->assertTrue(TableViewRegistry::exists($key), $key);
            $this->assertTrue(TableViewRegistry::canAccess($this->finance, $key), $key);
            $this->assertTrue(TableViewRegistry::canAccess($this->admin, $key), $key);
            $this->assertTrue(TableViewRegistry::canShareTeam($this->finance, $key), $key);
            $this->assertFalse(TableViewRegistry::canAccess($this->purchasing, $key), $key);
            $this->assertFalse(TableViewRegistry::canAccess($this->localSupplier, $key), $key);
            $this->assertFalse(TableViewRegistry::canShareTeam($this->localSupplier, $key), $key);
        }

        $consolidateKey = 'purchasing.po.consolidate_awards';
        $this->assertTrue(TableViewRegistry::exists($consolidateKey));
        $this->assertTrue(TableViewRegistry::canAccess($this->purchasing, $consolidateKey));
        $this->assertTrue(TableViewRegistry::canShareTeam($this->purchasing, $consolidateKey));
        $this->assertFalse(TableViewRegistry::canAccess($this->finance, $consolidateKey));
        $this->assertFalse(TableViewRegistry::canAccess($this->importSupplier, $consolidateKey));
        $this->assertFalse(TableViewRegistry::canShareTeam($this->importSupplier, $consolidateKey));
    }

    public function test_drp_batches_created_at_qbe_and_cell_raw_align_with_business_timezone(): void
    {
        config(['app.business_timezone' => 'Asia/Jakarta']);

        $batch = PaymentBatch::create([
            'batch_number' => 'DRP-TZ-WIB-001',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_DRAFT,
            'total_subtotal' => '250000.00',
            'total_bank_fee' => '0.00',
            'total_net_amount' => '250000.00',
            'created_by' => $this->finance->id,
        ]);
        // 2026-10-01 18:30:00 UTC === 2026-10-02 01:30:00 Asia/Jakarta (WIB)
        $batch->forceFill(['created_at' => '2026-10-01 18:30:00'])->saveQuietly();

        $res = $this->actingAs($this->finance)
            ->getJson(route('finance.drp.supplier.batches.grid-data', [
                'filters' => [
                    'created_at' => ['op' => 'eq', 'val' => '2026-10-02'],
                ],
            ]))
            ->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertSame('DRP-TZ-WIB-001', $res->json('data.0.cells.batch_number.raw'));
        $this->assertSame('2026-10-02', $res->json('data.0.cells.created_at.raw'));
    }

    private function createSupplierCandidateInvoice(string $invoiceNumber, string $dpp, string $ppn, string $dueDate): LocalInvoice
    {
        return LocalInvoice::create([
            'submission_number' => uniqid('SUB-'),
            'supplier_id' => $this->localSupplier->id,
            'invoice_number' => $invoiceNumber,
            'invoice_date' => '2026-10-01',
            'po_number' => 'PO-LOCAL-'.rand(100, 999),
            'invoice_amount' => $dpp,
            'tax_amount' => $ppn,
            'status' => LocalInvoice::STATUS_READY_TO_PAY,
            'due_date' => $dueDate,
            'ready_to_pay_at' => now()->subHours(2),
            'submitted_at' => now()->subDay(),
        ]);
    }

    private function createAward(
        string $prNumber,
        string $materialName,
        string $currency,
        ExchangeRate $rate,
        float $weight,
        float $pricePerKg,
    ): PrItemAward {
        $period = Period::create([
            'name' => 'Wave2B Period '.rand(100, 9999),
            'month' => 10,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => $prNumber,
            'status' => 'bidding',
            'notes' => 'Wave2B test PR',
        ]);
        $prItem = PrItem::create([
            'pr_id' => $pr->id,
            'hs_code' => '7209.16.00',
            'material_name' => $materialName,
            'quantity' => 2,
            'shape' => PrItem::SHAPE_FLAT,
            'thickness' => 1.5,
            'width' => 100,
            'length' => 200,
            'weight_needed' => $weight,
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $this->importSupplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $rate->id,
            'status' => Quotation::STATUS_SUBMITTED,
            'estimated_delivery' => now()->addDays(14),
            'payment_terms' => 'TT 30 Days',
            'validity_period' => now()->addDays(30),
            'submitted_at' => now(),
        ]);
        $qItem = $quotation->items()->create([
            'pr_item_id' => $prItem->id,
            'is_available' => true,
            'available_qty' => 2,
            'offered_total_weight' => $weight,
            'price_per_kg' => $pricePerKg,
            'amount' => $weight * $pricePerKg,
        ]);

        return app(PrItemAwardService::class)->awardItem($prItem, $qItem, $this->purchasing);
    }

    private function assertNoStoreHeader(?string $cacheControl): void
    {
        $this->assertNotNull($cacheControl);
        $this->assertStringContainsString('no-store', strtolower($cacheControl));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function assertZeroRawHtml(array $rows): void
    {
        $serialized = json_encode($rows, JSON_THROW_ON_ERROR);
        $this->assertDoesNotMatchRegularExpression('/<(?:script|div|span|a\s|button|table|tr|td|input|img)\b/i', $serialized);
    }
}
