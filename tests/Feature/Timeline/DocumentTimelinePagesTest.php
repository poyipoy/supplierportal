<?php

namespace Tests\Feature\Timeline;

use App\Models\DocumentTimelineEvent;
use App\Models\LocalInvoice;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\UserPreferenceService;
use App\Support\StatusHelper;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class DocumentTimelinePagesTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;
    use TimelineDocuments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
        $this->purchasing->update(['name' => 'Ratna Purchasing Staff']);
    }

    public static function locales(): array
    {
        return ['english' => ['en'], 'indonesian' => ['id']];
    }

    #[DataProvider('locales')]
    public function test_requisition_order_shipment_and_claim_pages_show_the_history(string $locale): void
    {
        $po = $this->purchaseOrder();
        $pr = $po->quotations->first()->purchaseRequisition;
        $shipment = $this->shipment(['status' => 'submitted']);
        $claim = $this->claim($this->inspection($po, ['status' => 'ng']));
        foreach (['pr' => $pr, 'po' => $po, 'shipment' => $shipment, 'claim' => $claim] as $type => $document) {
            DocumentTimelineEvent::create([
                'subject_type' => $type, 'subject_id' => $document->id, 'event' => 'created',
                'actor_id' => $this->purchasing->id, 'reason' => 'INTERNAL remark', 'occurred_at' => now(),
            ]);
        }

        $pages = [
            ['pr-timeline', 'pr', route('purchasing.requisitions.show', $pr), $this->purchasing],
            ['po-timeline', 'po', route('purchasing.purchase-orders.show', $po), $this->purchasing],
            ['shipment-timeline', 'shipment', route('purchasing.shipments.show', $shipment), $this->purchasing],
            ['claim-timeline', 'claim', route('purchasing.claims.show', $claim), $this->purchasing],
            ['po-timeline', 'po', route('supplier.purchase-orders.show', $po), $this->supplier],
            ['shipment-timeline', 'shipment', route('supplier.shipments.show', $shipment), $this->supplier],
            ['claim-timeline', 'claim', route('supplier.claims.show', $claim), $this->supplier],
        ];

        foreach ($pages as [$pane, $type, $url, $viewer]) {
            $text = $this->pane($url, $viewer, $pane, $locale);

            $this->assertStringContainsString(__('timeline.title.created', ['document' => __('timeline.document.'.$type, locale: $locale)], $locale), $text, $url);
            if ($viewer->is($this->purchasing)) {
                $this->assertStringContainsString('Ratna Purchasing Staff', $text, $url);
                $this->assertStringContainsString('INTERNAL remark', $text, $url);
            } else {
                $this->assertStringContainsString('Purchasing ADASI', $text, $url);
                $this->assertStringNotContainsString('Ratna', $text, $url);
                $this->assertStringNotContainsString('INTERNAL', $text, $url);
            }
        }
    }

    public function test_the_page_header_and_the_history_show_the_same_time(): void
    {
        $claim = $this->claim($this->inspection($this->purchaseOrder(), ['status' => 'ng']));
        $claim->forceFill(['created_at' => '2026-12-23 23:05:00'])->saveQuietly();

        foreach ([[route('purchasing.claims.show', $claim), $this->purchasing], [route('supplier.claims.show', $claim), $this->supplier]] as [$url, $viewer]) {
            $page = $this->actingAs($viewer)->get($url)->assertOk();

            $page->assertSee('24 Dec 2026, 06:05 WIB')->assertDontSee('23 Dec 2026, 23:05')->assertDontSee('23 December 2026');
        }
    }

    public function test_facts_that_are_not_events_stay_above_the_list(): void
    {
        $po = $this->purchaseOrder(['estimated_arrival' => '2026-01-15', 'status' => 'overdue']);
        $po->documents()->create(['doc_type' => 'invoice', 'status' => 'received']);

        $text = $this->pane(route('purchasing.purchase-orders.show', $po), $this->purchasing, 'po-timeline', 'en');

        $this->assertStringContainsString(__('purchasing.copy.estimated_arrival'), $text);
        $this->assertStringContainsString('2026', $text);
        $this->assertStringContainsString(__('purchasing.copy.material_arrival'), $text);
        $this->assertStringContainsString(__('purchasing.copy.invoice_document'), $text);
        $this->assertStringContainsString(StatusHelper::shipmentDocLabel('received'), $text);

        $poHtml = $this->actingAs($this->purchasing)->get(route('purchasing.purchase-orders.show', $po))->assertOk()->getContent();
        $poDom = new DOMDocument;
        @$poDom->loadHTML('<?xml encoding="utf-8">'.$poHtml);
        $poXpath = new DOMXPath($poDom);
        $this->assertGreaterThanOrEqual(2, $poXpath->query("//*[@id='po-timeline']//h2")->length);
        $this->assertGreaterThanOrEqual(1, $poXpath->query("//*[@id='po-timeline']//h3")->length);

        $pr = $po->quotations->first()->purchaseRequisition;
        $prHtml = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.show', $pr))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="pr-deadline"', $prHtml);
        $prDom = new DOMDocument;
        @$prDom->loadHTML('<?xml encoding="utf-8">'.$prHtml);
        $prXpath = new DOMXPath($prDom);
        $this->assertGreaterThanOrEqual(1, $prXpath->query("//*[@id='pr-timeline']//h2")->length);
        $this->assertSame(0, $prXpath->query("//*[@id='pr-timeline']//h3")->length);
    }

    #[DataProvider('locales')]
    public function test_invoice_pages_show_names_to_staff_and_roles_to_the_supplier(string $locale): void
    {
        SupplierScope::firstOrCreate(['supplier_id' => $this->supplier->id, 'scope' => 'local']);
        $finance = User::factory()->create(['role' => 'finance', 'name' => 'Fajar Finance Staff']);
        $accounting = User::factory()->create(['role' => 'accounting']);
        $invoice = LocalInvoice::create([
            'supplier_id' => $this->supplier->id, 'invoice_number' => 'INV-TL-9', 'submission_number' => 'SUB-TL-9',
            'invoice_date' => '2026-11-01', 'po_source' => 'MANUAL', 'po_number' => 'PO-TL-9',
            'status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, 'currency' => 'IDR',
            'invoice_amount' => 1000, 'tax_amount' => 0, 'submitted_at' => now(),
        ]);
        $invoice->statusHistories()->create([
            'to_status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, 'actor_id' => $finance->id,
            'event' => 'revision_requested', 'notes' => 'Please attach the signed page',
        ]);

        foreach ([
            [route('finance.invoices.show', $invoice), $finance, 'Fajar Finance Staff'],
            [route('purchasing.local-invoices.show', $invoice), $this->purchasing, 'Fajar Finance Staff'],
            [route('accounting.invoices.show', $invoice), $accounting, 'Fajar Finance Staff'],
            [route('local-supplier.invoices.show', $invoice), $this->supplier, 'Finance ADASI'],
        ] as [$url, $viewer, $actor]) {
            $text = $this->pane($url, $viewer, 'invoice-timeline', $locale);

            $this->assertStringContainsString($actor, $text, $url);
            $this->assertStringContainsString('Please attach the signed page', $text, $url);
            if ($viewer->is($this->supplier)) {
                $this->assertStringNotContainsString('Fajar', $text, $url);
            }
        }
    }

    private function pane(string $url, User $viewer, string $id, string $locale): string
    {
        app(UserPreferenceService::class)->saveLocale($viewer, $locale);
        $html = $this->actingAs($viewer->fresh())->get($url)->assertOk()->getContent();

        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$html);
        $panes = (new DOMXPath($dom))->query("//*[@id='{$id}']");

        $this->assertSame(1, $panes->length, "{$url} has no pane #{$id}");

        return preg_replace('/\s+/', ' ', $panes->item(0)->textContent);
    }
}
