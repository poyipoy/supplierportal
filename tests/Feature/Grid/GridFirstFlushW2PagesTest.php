<?php

namespace Tests\Feature\Grid;

use App\Models\Announcement;
use App\Models\Department;
use App\Models\MaintenanceRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GridFirstFlushW2PagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $purchasing;

    private User $finance;

    private User $importSupplier;

    private User $localSupplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->importSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->localSupplier->supplierScopes()->delete();
        $this->localSupplier->supplierScopes()->create(['scope' => 'local']);
    }

    public function test_departments_grid_serves_all_three_prefixes_and_blocks_unauthorized_roles(): void
    {
        $dept = Department::create(['name' => 'Engineering W2', 'is_active' => true]);

        foreach ([
            [$this->admin, 'admin.departments'],
            [$this->purchasing, 'purchasing.master-data.departments'],
            [$this->finance, 'finance.departments'],
        ] as [$actor, $prefix]) {
            $html = $this->actingAs($actor)->get(route($prefix.'.index'))->assertOk()->getContent();
            $this->assertStringContainsString('data-adasi-ag-grid', $html);
            $this->assertStringContainsString('departments.index', $html);
            $this->assertMainHasNoLegacyTable($html);

            $res = $this->actingAs($actor)
                ->getJson(route($prefix.'.grid-data', ['search' => 'Engineering']))
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private');
            $this->assertStringNotContainsString('<', (string) $res->getContent());
            $this->assertSame([$dept->getRouteKey()], collect($res->json('data'))->pluck('id')->all());
        }

        $this->actingAs($this->importSupplier)->getJson(route('admin.departments.grid-data'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.departments.show', ['department' => $dept->id]))->assertNotFound();
    }

    public function test_admin_maintenance_grid_renders_filters_and_restricts_to_admin(): void
    {
        $record = MaintenanceRecord::create([
            'type' => MaintenanceRecord::TYPE_GLOBAL,
            'status' => MaintenanceRecord::STATUS_DRAFT,
            'title' => 'W2 Planned Maintenance',
            'description' => 'Testing grid endpoint.',
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        $html = $this->actingAs($this->admin)->get(route('admin.maintenance.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $html);
        $this->assertStringContainsString('admin.maintenance', $html);
        $this->assertMainHasNoLegacyTable($html);

        $res = $this->actingAs($this->admin)
            ->getJson(route('admin.maintenance.grid-data', ['search' => 'Planned']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('<', (string) $res->getContent());
        $this->assertSame([$record->getRouteKey()], collect($res->json('data'))->pluck('id')->all());

        $this->actingAs($this->purchasing)->getJson(route('admin.maintenance.grid-data'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.maintenance.show', ['maintenance' => $record->id]))->assertNotFound();
    }

    public function test_announcements_grids_for_admin_import_supplier_and_local_supplier_enforce_publication_and_scope(): void
    {
        $published = Announcement::create([
            'title' => 'Holiday Receiving Schedule',
            'content' => 'Warehouse closes early on Friday.',
            'created_by' => $this->admin->id,
            'published_at' => now()->subHour(),
        ]);
        $draft = Announcement::create([
            'title' => 'Internal Draft Only',
            'content' => 'Not ready for suppliers.',
            'created_by' => $this->admin->id,
            'published_at' => null,
        ]);

        // Admin sees both published and draft; supports JSON toggle & delete.
        $aHtml = $this->actingAs($this->admin)->get(route('admin.announcements.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $aHtml);
        $this->assertStringContainsString('admin.announcements', $aHtml);
        $this->assertMainHasNoLegacyTable($aHtml);

        $aRes = $this->actingAs($this->admin)
            ->getJson(route('admin.announcements.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('<', (string) $aRes->getContent());
        $this->assertCount(2, $aRes->json('data'));

        // Import supplier sees ONLY published; draft 404 on show; local supplier blocked.
        $sHtml = $this->actingAs($this->importSupplier)->get(route('supplier.announcements.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $sHtml);
        $this->assertStringContainsString('supplier.announcements', $sHtml);
        $this->assertStringContainsString('"drillAction":"detail"', $sHtml);

        $sRes = $this->actingAs($this->importSupplier)
            ->getJson(route('supplier.announcements.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([(string) $published->id], collect($sRes->json('data'))->pluck('id')->all());
        $this->actingAs($this->importSupplier)->get(route('supplier.announcements.show', $draft->id))->assertNotFound();
        $this->actingAs($this->localSupplier)->getJson(route('supplier.announcements.grid-data'))->assertForbidden();

        // Local supplier sees ONLY published; show route works for published & 404 for draft; import supplier blocked.
        $lHtml = $this->actingAs($this->localSupplier)->get(route('local-supplier.information'))->assertOk()->getContent();
        $this->assertStringContainsString('data-adasi-ag-grid', $lHtml);
        $this->assertStringContainsString('local_supplier.information', $lHtml);
        $this->assertStringContainsString('"drillAction":"detail"', $lHtml);

        $lRes = $this->actingAs($this->localSupplier)
            ->getJson(route('local-supplier.information.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([(string) $published->id], collect($lRes->json('data'))->pluck('id')->all());
        $this->actingAs($this->localSupplier)->get(route('local-supplier.information.show', $published->id))->assertOk()->assertSee('Holiday Receiving Schedule');
        $this->actingAs($this->localSupplier)->get(route('local-supplier.information.show', $draft->id))->assertNotFound();
        $this->actingAs($this->importSupplier)->getJson(route('local-supplier.information.grid-data'))->assertForbidden();
    }

    private function assertMainHasNoLegacyTable(string $html): void
    {
        $main = preg_match('/<main\b[^>]*>(.*?)<\/main>/is', $html, $matches) === 1 ? $matches[1] : $html;
        $this->assertFalse(str_contains($main, '<table'), 'Main page content must not render a legacy HTML <table>.');
    }
}
