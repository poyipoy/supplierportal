<?php

namespace Tests\Feature\Ui;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Infor LN zoom headers: a lookup column that refers to a master record carries a
 * `source_url` to that master's session, resolved per role. Clicking it opens the
 * source page instead of sorting; roles that cannot open the page get null.
 */
class LookupColumnSourceTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string|null> */
    private function sources(User $user, string $entity, array $query = []): array
    {
        $columns = $this->actingAs($user)
            ->getJson(route('ui.lookups.index', ['entity' => $entity, ...$query]))
            ->assertOk()
            ->json('columns');

        return collect($columns)->mapWithKeys(fn (array $c) => [$c['key'] => $c['source_url']])->all();
    }

    public function test_supplier_lookup_links_identity_columns_to_the_role_vendor_list(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);

        $import = $this->sources($purchasing, 'suppliers', ['context' => 'import']);
        $this->assertSame(route('purchasing.import-suppliers.index', [], false), $import['name']);
        $this->assertSame(route('purchasing.import-suppliers.index', [], false), $import['code']);
        $this->assertNull($import['email'], 'attribute columns have no source session');
        $this->assertNull($import['address']);

        $local = $this->sources($purchasing, 'suppliers', ['context' => 'local']);
        $this->assertSame(route('purchasing.local-vendors.index', [], false), $local['name']);

        $this->assertSame(route('finance.vendor-master.index', [], false), $this->sources($finance, 'suppliers', ['context' => 'local'])['name']);
    }

    public function test_source_url_is_withheld_from_roles_that_cannot_open_the_page(): void
    {
        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true]);

        $this->assertSame([], array_filter($this->sources($ga, 'suppliers', ['context' => 'local'])));
        $this->assertSame([], array_filter($this->sources($qc, 'materials')));
        $this->assertSame([], array_filter($this->sources($qc, 'periods')));
    }

    public function test_master_data_lookups_link_to_their_master_session(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->assertSame(route('purchasing.periods.index', [], false), $this->sources($purchasing, 'periods')['name']);
        $this->assertSame(route('purchasing.master-data.material-hs-code.index', [], false), $this->sources($purchasing, 'materials')['material_code']);
        $this->assertSame(route('admin.material-hs-code.index', [], false), $this->sources($admin, 'hs_code_rules')['hs_code']);
        $this->assertSame(route('purchasing.master-data.departments.index', [], false), $this->sources($purchasing, 'departments')['name']);
        $this->assertSame(route('admin.users.index', [], false), $this->sources($admin, 'users')['name']);
        $this->assertSame([], array_filter($this->sources($admin, 'units')), 'the unit catalog has no source page');

        $localPos = $this->sources($purchasing, 'local_pos', ['context' => 'local']);
        $this->assertSame(route('purchasing.local-procurement.index', [], false), $localPos['po_number']);
        $this->assertSame(route('purchasing.local-procurement.index', [], false), $localPos['pr_number']);
        $this->assertSame(route('purchasing.local-vendors.index', [], false), $localPos['supplier_name']);
        $this->assertNull($localPos['po_date']);
        $this->assertNull($localPos['status']);

        $localPrsPurchasing = $this->sources($purchasing, 'local_prs');
        $this->assertSame(route('purchasing.local-procurement.index', [], false), $localPrsPurchasing['pr_number']);
        $this->assertSame(route('purchasing.local-procurement.index', [], false), $localPrsPurchasing['po_number']);
        $this->assertNull($localPrsPurchasing['status']);
        $this->assertNull($localPrsPurchasing['po_date']);

        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $localPrsFinance = $this->sources($finance, 'local_prs');
        $this->assertSame(route('finance.local-procurement.index', [], false), $localPrsFinance['pr_number']);
        $this->assertSame(route('finance.local-procurement.index', [], false), $localPrsFinance['po_number']);

        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $empGa = $this->sources($ga, 'employees');
        $this->assertSame(route('ga.employees.index', [], false), $empGa['name']);
        $this->assertNull($empGa['department']);

        $empFinance = $this->sources($finance, 'employees');
        $this->assertSame(route('finance.employees.index', [], false), $empFinance['name']);
        $this->assertSame(route('finance.departments.index', [], false), $empFinance['department']);

        $empPurchasing = $this->sources($purchasing, 'employees');
        $this->assertNull($empPurchasing['name']);
        $this->assertSame(route('purchasing.master-data.departments.index', [], false), $empPurchasing['department']);
    }
}
