<?php

namespace Tests\Feature;

use App\Models\LocalInvoice;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ExportDocumentLookupTest extends TestCase
{
    use RefreshDatabase;

    public function test_endpoint_enforces_authentication_known_keys_and_role_authorization(): void
    {
        $this->getJson(route('exports.document-lookup', ['export_key' => 'purchasing.po']))->assertUnauthorized();

        $this->actingAs($this->user('purchasing'));
        $this->lookup('nonexistent.export')->assertNotFound();
        $this->lookup('finance.local-invoices')->assertForbidden();
        $this->getJson(route('exports.document-lookup'))->assertUnprocessable()->assertJsonValidationErrors('export_key');
        $this->lookup('purchasing.po', ['per_page' => 500])->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->lookup('purchasing.po', ['sort_col' => 'id desc'])->assertUnprocessable()->assertJsonValidationErrors('sort_col');

        $this->actingAs($this->user('supplier'));
        foreach (['purchasing.po', 'purchasing.pr', 'purchasing.quotations', 'purchasing.shipments', 'finance.local-invoices', 'finance.payment-vouchers'] as $key) {
            $this->lookup($key)->assertForbidden();
        }

        $this->actingAs($this->user('finance'));
        $this->lookup('purchasing.po')->assertForbidden();
    }

    public function test_requisition_zoom_lists_numbered_requests_and_follows_the_dialog_filters(): void
    {
        $purchasing = $this->user('purchasing', 'Dewi Purchasing');
        [$november, $december] = [$this->period($purchasing, 11), $this->period($purchasing, 12)];
        $this->requisition($purchasing, $november, 'REQ/11/2026/501', 'SS400 Plate');
        $this->requisition($purchasing, $december, 'REQ/12/2026/502', 'S45C Round', 'submitted');
        $this->requisition($purchasing, $december, null, 'Draft Material', 'draft');

        $this->actingAs($purchasing);

        $response = $this->lookup('purchasing.pr')
            ->assertOk()
            ->assertJsonPath('title', 'Purchase Requisitions')
            ->assertJsonPath('pagination.total', 2);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertNull($response->json('context_bar'));
        $this->assertSame(['pr_number', 'period', 'materials', 'creator', 'status', 'date'], array_column($response->json('columns'), 'key'));
        $row = collect($response->json('rows'))->firstWhere('value', 'REQ/11/2026/501');
        $this->assertSame('SS400 Plate', $row['cells']['materials']);
        $this->assertSame('Dewi Purchasing', $row['cells']['creator']);

        $narrowed = $this->lookup('purchasing.pr', ['period_id' => $december->id])->assertOk();
        $this->assertSame(['REQ/12/2026/502'], $this->values($narrowed));
        $this->assertSame('Period', $narrowed->json('context_bar.code'));

        // An unusable sibling filter stops narrowing the list; the export itself reports it.
        $this->assertCount(2, $this->values($this->lookup('purchasing.pr', ['start_date' => '2026-12-31', 'end_date' => '2026-01-01'])->assertOk()));
    }

    public function test_search_column_filters_sorting_and_paging_work_like_the_other_zooms(): void
    {
        $purchasing = $this->user('purchasing');
        $period = $this->period($purchasing, 11);
        foreach (range(1, 12) as $number) {
            $this->requisition($purchasing, $period, sprintf('REQ/11/2026/%03d', $number), $number === 7 ? 'SKD11 Flat' : 'SS400 Plate');
        }
        $this->actingAs($purchasing);

        $first = $this->lookup('purchasing.pr', ['per_page' => 10, 'sort_col' => 'pr_number'])->assertOk();
        $this->assertSame('REQ/11/2026/001', $this->values($first)[0]);
        $this->assertSame(['page' => 1, 'per_page' => 10, 'total' => 12, 'last_page' => 2, 'from' => 1, 'to' => 10], $first->json('pagination'));
        $second = $this->lookup('purchasing.pr', ['per_page' => 10, 'sort_col' => 'pr_number', 'page' => 2])->assertOk();
        $this->assertSame(['REQ/11/2026/011', 'REQ/11/2026/012'], $this->values($second));
        // The dialog fetches one block of LOOKUP_BLOCK_SIZE (50) rows per query; the server must keep honouring that page size.
        $this->assertSame(50, $this->lookup('purchasing.pr', ['per_page' => 50])->assertOk()->json('pagination.per_page'));

        $this->assertSame(['REQ/11/2026/007'], $this->values($this->lookup('purchasing.pr', ['search' => 'skd11'])));
        $this->assertSame(['REQ/11/2026/007'], $this->values($this->lookup('purchasing.pr', ['filters' => ['materials' => 'SKD11']])));
        $this->assertCount(11, $this->values($this->lookup('purchasing.pr', ['filters' => ['materials' => ['op' => 'not_contains', 'val' => 'SKD11']]])));
        // A column filter treats wildcards as literal text, and an unknown column is ignored.
        $this->assertSame([], $this->values($this->lookup('purchasing.pr', ['filters' => ['materials' => '%']])));
        $this->assertCount(12, $this->values($this->lookup('purchasing.pr', ['filters' => ['password' => 'x']])));
    }

    public function test_purchase_order_and_shipment_zooms_never_cross_suppliers(): void
    {
        $purchasing = $this->user('purchasing');
        [$alpha, $beta] = [$this->user('supplier', 'PT Alpha Metals'), $this->user('supplier', 'PT Beta Steel')];
        foreach ([[$alpha, '001'], [$beta, '002']] as [$owner, $suffix]) {
            PurchaseOrder::create(['supplier_id' => $owner->id, 'created_by' => $purchasing->id, 'po_number' => 'PO/11/2026/'.$suffix, 'currency' => 'USD', 'status' => 'active']);
            Shipment::create(['shipment_number' => 'SHP/11/2026/'.$suffix, 'supplier_id' => $owner->id, 'created_by' => $owner->id, 'status' => Shipment::STATUS_SUBMITTED, 'shipment_date' => '2026-11-15']);
        }

        $this->actingAs($purchasing);
        $this->assertEqualsCanonicalizing(['PO/11/2026/001', 'PO/11/2026/002'], $this->values($this->lookup('purchasing.po')));
        $filtered = $this->lookup('purchasing.po', ['supplier_id' => $beta->getRouteKey()])->assertOk();
        $this->assertSame(['PO/11/2026/002'], $this->values($filtered));
        $this->assertSame('PT Beta Steel', $filtered->json('rows.0.cells.supplier_name'));
        $this->assertSame(['SHP/11/2026/001'], $this->values($this->lookup('purchasing.shipments', ['filters' => ['supplier_name' => 'Alpha']])));

        $this->actingAs($alpha);
        foreach (['supplier.po' => 'PO/11/2026/001', 'supplier.shipments' => 'SHP/11/2026/001'] as $key => $own) {
            // Neither a forged owner, a column filter, nor a broken sibling filter widens the list.
            foreach ([[], ['supplier_id' => $beta->getRouteKey()], ['filters' => ['supplier_name' => 'Beta']], ['start_date' => '2026-12-31', 'end_date' => '2026-01-01']] as $params) {
                $response = $this->lookup($key, $params)->assertOk();
                $this->assertSame([$own], $this->values($response));
                $this->assertNotContains('supplier_name', array_column($response->json('columns'), 'key'));
            }
            $this->assertSame([], $this->values($this->lookup($key, ['search' => '002'])));
        }
    }

    public function test_quotation_zoom_lists_purchase_requests_the_user_can_export(): void
    {
        $purchasing = $this->user('purchasing');
        [$alpha, $beta] = [$this->user('supplier', 'PT Alpha Metals'), $this->user('supplier', 'PT Beta Steel')];
        $period = $this->period($purchasing, 11);
        $quoted = $this->requisition($purchasing, $period, 'REQ/11/2026/601', 'SS400 Plate');
        $open = $this->requisition($purchasing, $period, 'REQ/11/2026/602', 'S45C Round');
        $foreign = $this->requisition($purchasing, $period, 'REQ/11/2026/603', 'SUS316 Secret');
        $quoted->invitedSuppliers()->attach($alpha->id, ['invited_at' => now()]);
        $open->invitedSuppliers()->attach($alpha->id, ['invited_at' => now()]);
        $foreign->invitedSuppliers()->attach($beta->id, ['invited_at' => now()]);
        Quotation::create(['pr_id' => $quoted->id, 'supplier_id' => $alpha->id, 'currency' => 'USD', 'status' => Quotation::STATUS_SUBMITTED, 'submitted_at' => now()]);

        $this->actingAs($purchasing);
        $this->assertSame(['REQ/11/2026/601'], $this->values($this->lookup('purchasing.quotations')));
        $this->assertSame([], $this->values($this->lookup('purchasing.quotations', ['supplier_id' => $beta->getRouteKey()])));

        $this->actingAs($alpha);
        $this->assertEqualsCanonicalizing(['REQ/11/2026/601', 'REQ/11/2026/602'], $this->values($this->lookup('supplier.quotations')));
        $this->assertSame(['REQ/11/2026/602'], $this->values($this->lookup('supplier.quotations', ['status' => 'unresponded'])));
        $this->assertSame([], $this->values($this->lookup('supplier.quotations', ['search' => 'SUS316'])));
    }

    public function test_invoice_zoom_follows_the_accounting_report(): void
    {
        $supplier = $this->user('supplier', 'PT Lokal Jaya');
        foreach ([['001', LocalInvoice::STATUS_READY_TO_PAY], ['002', LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT]] as [$suffix, $status]) {
            LocalInvoice::create([
                'supplier_id' => $supplier->id, 'submission_number' => 'LSI-2026-'.$suffix, 'invoice_number' => 'INV-LOCAL-'.$suffix,
                'invoice_date' => '2026-11-10', 'submitted_at' => '2026-11-10 10:00:00', 'po_number' => 'LPO-'.$suffix, 'currency' => 'IDR',
                'invoice_amount' => '1500000.00', 'tax_amount' => '165000.00', 'status' => $status, 'due_date' => '2026-12-10',
            ]);
        }

        $this->actingAs($this->user('finance'));
        $this->assertEqualsCanonicalizing(['INV-LOCAL-001', 'INV-LOCAL-002'], $this->values($this->lookup('finance.local-invoices')));
        $this->assertSame(['INV-LOCAL-002'], $this->values($this->lookup('finance.local-invoices', ['filters' => ['po_number' => 'LPO-002']])));

        $this->actingAs($this->user('accounting'));
        $this->assertSame(['INV-LOCAL-001'], $this->values($this->lookup('accounting.local-invoices', ['report' => 'payments'])));
        $this->assertCount(2, $this->values($this->lookup('accounting.local-invoices', ['report' => 'register'])));
    }

    /** @param  array<string, mixed>  $params */
    private function lookup(string $key, array $params = []): TestResponse
    {
        return $this->getJson(route('exports.document-lookup', ['export_key' => $key, ...$params]));
    }

    /** @return list<string> */
    private function values(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('rows'), 'value');
    }

    private function user(string $role, ?string $name = null): User
    {
        return User::factory()->create(['role' => $role, ...($name === null ? [] : ['name' => $name])]);
    }

    private function period(User $creator, int $month): Period
    {
        return Period::create(['name' => 'Batch '.$month, 'month' => $month, 'year' => 2026, 'status' => 'open', 'created_by' => $creator->id]);
    }

    private function requisition(User $creator, Period $period, ?string $number, string $material, string $status = 'bidding'): PurchaseRequisition
    {
        $pr = PurchaseRequisition::create(['period_id' => $period->id, 'created_by' => $creator->id, 'pr_number' => $number, 'status' => $status]);
        $pr->items()->create(['hs_code' => '7208', 'material_name' => $material, 'quantity' => 2, 'shape' => 'Flat', 'weight_needed' => 20]);

        return $pr;
    }
}
