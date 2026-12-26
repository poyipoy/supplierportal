<?php

namespace Tests\Feature\Timeline;

use App\Models\DocumentTimelineEvent;
use App\Models\LocalPurchaseOrder;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\HashidCodec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Maintenance\MaintenanceFixtures;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class ContextPanelTimelineTest extends TestCase
{
    use MaintenanceFixtures;
    use ProcurementFixtures;
    use RefreshDatabase;
    use TimelineDocuments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
        $this->purchasing->update(['name' => 'Ratna Purchasing Staff']);
    }

    public function test_staff_get_the_timeline_as_text_without_markup_and_without_caching(): void
    {
        $po = $this->recordedPurchaseOrder();

        $response = $this->actingAs($this->purchasing)->getJson(route('context-panel.timeline', ['import-po', $po->hash]));

        $response->assertOk()
            ->assertJsonPath('entries.0.title', __('timeline.title.created', ['document' => __('timeline.document.po')]))
            ->assertJsonPath('entries.0.actor_text', __('timeline.actor.by', ['actor' => 'Ratna Purchasing Staff']))
            ->assertJsonPath('entries.0.datetime', '2026-11-02T02:00:00+00:00');
        $this->assertStringContainsString('WIB', $response->json('entries.0.time_text'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('<', $response->getContent());
    }

    public function test_the_supplier_sees_the_role_and_another_supplier_nothing(): void
    {
        $po = $this->recordedPurchaseOrder();
        $rival = User::factory()->create(['role' => 'supplier']);
        $url = route('context-panel.timeline', ['import-po', $po->hash]);

        $response = $this->actingAs($this->supplier)->getJson($url)->assertOk()
            ->assertJsonPath('entries.0.actor_text', __('timeline.actor.by', ['actor' => __('timeline.actor.purchasing')]));
        $this->assertStringNotContainsString('Ratna', $response->getContent());

        $this->actingAs($rival)->getJson($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'ga']))->getJson($url)->assertForbidden();
    }

    public function test_a_raw_id_and_an_unknown_type_are_not_found(): void
    {
        $po = $this->recordedPurchaseOrder();
        $this->actingAs($this->purchasing);

        $this->getJson('/context-panel/import-po/'.$po->id.'/timeline')->assertNotFound();
        $this->getJson('/context-panel/shipment/'.$po->hash.'/timeline')->assertNotFound();
        $this->getJson(route('context-panel.timeline', ['import-po', HashidCodec::encode($po->id + 999)]))->assertNotFound();
    }

    public function test_guests_and_global_maintenance_are_turned_away(): void
    {
        $url = route('context-panel.timeline', ['import-po', $this->recordedPurchaseOrder()->hash]);

        $this->getJson($url)->assertUnauthorized();

        $this->activeMaintenance(User::factory()->create(['role' => 'admin']));
        $this->actingAs($this->purchasing)->getJson($url)->assertStatus(503);
    }

    public function test_an_entity_without_history_answers_with_an_empty_list_and_offers_no_tab(): void
    {
        $localPo = LocalPurchaseOrder::create([
            'po_number' => 'LPO-TL-1', 'supplier_id' => $this->supplier->id, 'total_amount' => 1000,
            'currency' => 'IDR', 'status' => 'OPEN', 'po_date' => '2026-11-01', 'source' => LocalPurchaseOrder::SOURCE_MANUAL,
            'created_by' => $this->purchasing->id,
        ]);
        $po = $this->recordedPurchaseOrder();
        $this->actingAs($this->purchasing);

        $this->getJson(route('context-panel.timeline', ['local-po', $localPo->hash]))
            ->assertOk()->assertExactJson(['entries' => [], 'notices' => [], 'empty' => __('timeline.empty')]);
        $this->getJson(route('context-panel.show', ['local-po', $localPo->hash]))->assertOk()->assertJsonPath('timeline_url', null);
        $this->assertStringEndsWith(
            '/context-panel/import-po/'.$po->hash.'/timeline',
            $this->getJson(route('context-panel.show', ['import-po', $po->hash]))->assertOk()->json('timeline_url'),
        );
    }

    private function recordedPurchaseOrder(): PurchaseOrder
    {
        $po = $this->purchaseOrder();
        DocumentTimelineEvent::create([
            'subject_type' => 'po', 'subject_id' => $po->id, 'event' => 'created', 'to_status' => 'active',
            'actor_id' => $this->purchasing->id, 'occurred_at' => '2026-11-02 02:00:00',
        ]);

        return $po;
    }
}
