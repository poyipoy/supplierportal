<?php

namespace Tests\Feature\Grid;

use App\Exports\LocalInvoicesExport;
use App\Exports\PurchaseOrdersExport;
use App\Models\Conversation;
use App\Models\ExportJob;
use App\Models\Message;
use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GridFirstFlushW1PagesTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $otherPurchasing;

    private User $supplier;

    private User $otherSupplier;

    private User $localSupplier;

    private User $finance;

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->otherPurchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->otherSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->localSupplier->supplierScopes()->delete();
        $this->localSupplier->supplierScopes()->create(['scope' => 'local']);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->period = Period::create([
            'name' => 'W1 Period',
            'month' => 11,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $admin->id,
        ]);
    }

    public function test_supplier_requests_grid_renders_enforces_isolation_and_rejects_unknown_columns(): void
    {
        $visible = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/W1/2026/001',
            'status' => 'submitted',
        ]);
        $visible->invitedSuppliers()->attach($this->supplier->id, ['invited_at' => now()]);

        $hidden = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/W1/2026/002',
            'status' => 'submitted',
        ]);
        $hidden->invitedSuppliers()->attach($this->otherSupplier->id, ['invited_at' => now()]);

        $html = $this->actingAs($this->supplier)->get(route('supplier.requests.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString('supplier.requests', $html);
        $this->assertStringContainsString('"drillAction":"detail"', $html);
        $this->assertMainHasNoLegacyTable($html);

        $res = $this->actingAs($this->supplier)
            ->getJson(route('supplier.requests.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->assertStringNotContainsString('<', (string) $res->getContent());
        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertSame([$visible->getRouteKey()], $ids);
        $this->assertNotContains($hidden->getRouteKey(), $ids);

        // Unknown sort/filter columns ignored safely without SQL errors.
        $this->actingAs($this->supplier)
            ->getJson(route('supplier.requests.grid-data', ['sort' => 'nonexistent_col:asc']))
            ->assertOk();

        // Cross-role and local-scope refusal.
        $this->actingAs($this->purchasing)->getJson(route('supplier.requests.grid-data'))->assertForbidden();
        $this->actingAs($this->localSupplier)->getJson(route('supplier.requests.grid-data'))->assertForbidden();
        $this->actingAs($this->supplier)->get(route('supplier.requests.show', ['pr_id' => $visible->id]))->assertNotFound();
    }

    public function test_purchasing_and_supplier_conversations_grids_isolate_participants_and_support_search_and_unread(): void
    {
        $pr = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/CHAT/2026/001',
            'status' => 'submitted',
        ]);

        $mine = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
            'status' => Conversation::STATUS_WAITING_PURCHASING,
        ]);
        Message::create([
            'conversation_id' => $mine->id,
            'sender_id' => $this->supplier->id,
            'body' => 'Special tungsten alloy lead time confirmation',
        ]);

        $foreign = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->otherPurchasing->id,
            'supplier_user_id' => $this->otherSupplier->id,
            'status' => Conversation::STATUS_OPEN,
        ]);
        Message::create([
            'conversation_id' => $foreign->id,
            'sender_id' => $this->otherSupplier->id,
            'body' => 'Foreign private conversation text',
        ]);

        // Purchasing render + endpoint + search + unread count + isolation
        $pHtml = $this->actingAs($this->purchasing)->get(route('purchasing.conversations.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $pHtml);
        $this->assertStringContainsString('purchasing.conversations', $pHtml);
        $this->assertMainHasNoLegacyTable($pHtml);

        $pRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.conversations.grid-data', ['search' => 'tungsten']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('<', (string) $pRes->getContent());
        $this->assertSame([$mine->getRouteKey()], collect($pRes->json('data'))->pluck('id')->all());
        $this->assertSame('1', (string) $pRes->json('data.0.cells.unread_count.raw'));

        // Supplier render + endpoint + isolation
        $sHtml = $this->actingAs($this->supplier)->get(route('supplier.conversations.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $sHtml);
        $this->assertStringContainsString('supplier.conversations', $sHtml);
        $this->assertMainHasNoLegacyTable($sHtml);

        $sRes = $this->actingAs($this->supplier)
            ->getJson(route('supplier.conversations.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('<', (string) $sRes->getContent());
        $this->assertSame([$mine->getRouteKey()], collect($sRes->json('data'))->pluck('id')->all());
        $this->assertSame('0', (string) $sRes->json('data.0.cells.unread_count.raw'));

        // Cross-role refusal & raw integer ID refusal
        $this->actingAs($this->supplier)->getJson(route('purchasing.conversations.grid-data'))->assertForbidden();
        $this->actingAs($this->purchasing)->getJson(route('supplier.conversations.grid-data'))->assertForbidden();
        $this->actingAs($this->localSupplier)->getJson(route('supplier.conversations.grid-data'))->assertForbidden();
        $this->actingAs($this->supplier)->get(route('supplier.conversations.show', ['id' => $mine->id]))->assertNotFound();
    }

    public function test_exports_history_grid_enforces_owner_and_domain_isolation(): void
    {
        $mine = ExportJob::create([
            'user_id' => $this->purchasing->id,
            'label' => 'My Import PO Export',
            'export_class' => PurchaseOrdersExport::class,
            'export_args' => [null, null, null, null, null, null],
            'file_name' => 'mine.xlsx',
            'format' => 'xlsx',
            'disk' => 'private',
            'status' => ExportJob::STATUS_QUEUED,
        ]);

        $otherUser = ExportJob::create([
            'user_id' => $this->otherPurchasing->id,
            'label' => 'Foreign Export',
            'export_class' => PurchaseOrdersExport::class,
            'export_args' => [null, null, null, null, null, null],
            'file_name' => 'foreign.xlsx',
            'format' => 'xlsx',
            'disk' => 'private',
            'status' => ExportJob::STATUS_COMPLETED,
        ]);

        $wrongDomain = ExportJob::create([
            'user_id' => $this->purchasing->id,
            'label' => 'Hidden Local Export',
            'export_class' => LocalInvoicesExport::class,
            'export_args' => [$this->purchasing->id, [], false],
            'file_name' => 'hidden-local.xlsx',
            'format' => 'xlsx',
            'disk' => 'private',
            'status' => ExportJob::STATUS_COMPLETED,
        ]);

        $html = $this->actingAs($this->purchasing)->get(route('exports.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString('exports.history', $html);
        $this->assertMainHasNoLegacyTable($html);

        $res = $this->actingAs($this->purchasing)
            ->getJson(route('exports.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.has_pending', true);

        $this->assertStringNotContainsString('<', (string) $res->getContent());
        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertSame([$mine->getRouteKey()], $ids);
        $this->assertNotContains($otherUser->getRouteKey(), $ids);
        $this->assertNotContains($wrongDomain->getRouteKey(), $ids);

        // Finance (local operator) sees zero purchasing exports.
        $this->actingAs($this->finance)
            ->getJson(route('exports.grid-data'))
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.has_pending', false);
    }

    private function assertMainHasNoLegacyTable(string $html): void
    {
        $main = preg_match('/<main\b[^>]*>(.*?)<\/main>/is', $html, $matches) === 1 ? $matches[1] : $html;
        $this->assertFalse(str_contains($main, '<table'), 'Main page content must not render a legacy HTML <table>.');
    }
}
