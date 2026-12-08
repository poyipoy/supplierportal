<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Models\UserTableView;
use App\Support\Grid\TableViewRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserTableViewPolicyTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasingA;

    private User $purchasingB;

    private User $finance;

    private User $supplier;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasingA = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->purchasingB = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
    }

    public function test_guest_unknown_table_and_unauthorized_roles_are_denied(): void
    {
        $this->getJson('/table-views/purchasing.purchase_orders')->assertUnauthorized();

        $this->actingAs($this->purchasingA)
            ->getJson('/table-views/unknown.table_key')
            ->assertNotFound();

        $this->actingAs($this->purchasingA)
            ->postJson('/table-views/unknown.table_key', ['name' => 'Bad', 'state' => []])
            ->assertNotFound();

        foreach ([$this->finance, $this->supplier, $this->admin] as $unauthorized) {
            $this->actingAs($unauthorized)
                ->getJson('/table-views/purchasing.purchase_orders')
                ->assertForbidden();

            $this->actingAs($unauthorized)
                ->postJson('/table-views/purchasing.purchase_orders', [
                    'name' => 'Blocked',
                    'state' => ['page_length' => 25],
                ])
                ->assertForbidden();
        }
    }

    public function test_owner_crud_default_toggle_and_ssr_default_injection_work(): void
    {
        $createA = $this->actingAs($this->purchasingA)
            ->postJson('/table-views/purchasing.purchase_orders', [
                'name' => 'High Value Focus',
                'scope' => UserTableView::SCOPE_PERSONAL,
                'is_default' => true,
                'state' => [
                    'columns_order' => ['po_number', 'total_idr', 'supplier_name', 'status', 'actions'],
                    'columns_visible' => ['po_number', 'total_idr', 'supplier_name', 'status', 'actions'],
                    'columns_widths' => ['po_number' => 190, 'total_idr' => 210],
                    'pinned_left' => ['po_number', 'total_idr'],
                    'page_length' => 50,
                    'sort' => [['col' => 'total_idr', 'dir' => 'desc']],
                    'qbe_filters' => ['status' => ['op' => 'eq', 'val' => 'overdue']],
                    'mmt_split_ratio' => 65,
                    'mmt_orientation' => 'horizontal',
                ],
            ])
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private');

        $viewAId = $createA->json('data.id');
        $this->assertNotEmpty($viewAId);
        $this->assertFalse(ctype_digit((string) $viewAId));

        // Duplicate name for same user & table returns 422
        $this->actingAs($this->purchasingA)
            ->postJson('/table-views/purchasing.purchase_orders', [
                'name' => 'High Value Focus',
                'state' => ['page_length' => 25],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        // Creating a second default view clears is_default on the first transactionally
        $createB = $this->actingAs($this->purchasingA)
            ->postJson('/table-views/purchasing.purchase_orders', [
                'name' => 'Compact ETA',
                'is_default' => true,
                'state' => ['page_length' => 100],
            ])
            ->assertCreated();

        $viewBId = $createB->json('data.id');

        $list = $this->actingAs($this->purchasingA)
            ->getJson('/table-views/purchasing.purchase_orders')
            ->assertOk()
            ->assertJsonPath('default_view_id', $viewBId)
            ->assertJsonPath('can_share_team_views', true);

        $firstInList = collect($list->json('personal'))->firstWhere('id', $viewAId);
        $this->assertFalse($firstInList['is_default']);

        // SSR page embeds user's default view immediately in grid config
        $ssrHtml = $this->actingAs($this->purchasingA)
            ->get(route('purchasing.purchase-orders.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Compact ETA', $ssrHtml);

        // PATCH updates name/state/default cleanly and prohibits changing scope or user_id
        $this->actingAs($this->purchasingA)
            ->patchJson("/table-views/{$viewAId}", [
                'name' => 'Renamed Focus',
                'is_default' => true,
                'state' => ['page_length' => 25],
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed Focus')
            ->assertJsonPath('data.is_default', true);

        $this->actingAs($this->purchasingA)
            ->patchJson("/table-views/{$viewAId}", ['scope' => UserTableView::SCOPE_TEAM])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scope']);

        // DELETE removes owner's view
        $this->actingAs($this->purchasingA)
            ->deleteJson("/table-views/{$viewAId}")
            ->assertNoContent();

        $this->assertDatabaseMissing('user_table_views', ['name' => 'Renamed Focus']);
    }

    public function test_hashid_urls_reject_raw_integer_ids_and_anti_idor_protects_personal_and_team_views(): void
    {
        $personalA = new UserTableView;
        $personalA->user_id = $this->purchasingA->id;
        $personalA->fill([
            'table_key' => 'purchasing.purchase_orders',
            'scope' => UserTableView::SCOPE_PERSONAL,
            'audience' => null,
            'name' => 'Private A',
            'is_default' => true,
            'state' => ['page_length' => 50],
        ]);
        $personalA->save();

        $teamA = new UserTableView;
        $teamA->user_id = $this->purchasingA->id;
        $teamA->fill([
            'table_key' => 'purchasing.purchase_orders',
            'scope' => UserTableView::SCOPE_TEAM,
            'audience' => 'role:purchasing',
            'name' => 'Shared Purchasing View',
            'is_default' => false,
            'state' => ['page_length' => 25],
        ]);
        $teamA->save();

        $crossRoleTeam = new UserTableView;
        $crossRoleTeam->user_id = $this->finance->id;
        $crossRoleTeam->fill([
            'table_key' => 'purchasing.purchase_orders',
            'scope' => UserTableView::SCOPE_TEAM,
            'audience' => 'role:finance',
            'name' => 'Cross Role Should Stay Hidden',
            'is_default' => false,
            'state' => ['page_length' => 25],
        ]);
        $crossRoleTeam->save();

        // Raw integer IDs MUST return 404 via DecodeHashids
        $this->actingAs($this->purchasingA)->patchJson("/table-views/{$personalA->id}", ['name' => 'Hack'])->assertNotFound();
        $this->actingAs($this->purchasingA)->deleteJson("/table-views/{$personalA->id}")->assertNotFound();
        $this->actingAs($this->purchasingA)->deleteJson('/table-views/not-a-valid-hash')->assertNotFound();

        // Teammate B sees ONLY same-audience team view (never A's personal view, never cross-role team view)
        $listB = $this->actingAs($this->purchasingB)
            ->getJson('/table-views/purchasing.purchase_orders')
            ->assertOk();

        $visibleNames = collect($listB->json('data'))->pluck('name')->all();
        $this->assertSame(['Shared Purchasing View'], $visibleNames);
        $this->assertFalse($listB->json('team.0.can_edit'));
        $this->assertFalse($listB->json('team.0.can_delete'));
        $this->assertNull($listB->json('default_view_id'));

        // Teammate B CANNOT update or delete A's personal OR team view (strict owner-only)
        $this->actingAs($this->purchasingB)
            ->patchJson('/table-views/'.$personalA->getRouteKey(), ['name' => 'Stolen'])
            ->assertForbidden();
        $this->actingAs($this->purchasingB)
            ->deleteJson('/table-views/'.$personalA->getRouteKey())
            ->assertForbidden();
        $this->actingAs($this->purchasingB)
            ->patchJson('/table-views/'.$teamA->getRouteKey(), ['name' => 'Tampered Team'])
            ->assertForbidden();
        $this->actingAs($this->purchasingB)
            ->deleteJson('/table-views/'.$teamA->getRouteKey())
            ->assertForbidden();

        // Mass-assigning user_id on create is rejected
        $this->actingAs($this->purchasingB)
            ->postJson('/table-views/purchasing.purchase_orders', [
                'user_id' => $this->purchasingA->id,
                'name' => 'Spoofed Owner',
                'state' => ['page_length' => 25],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['user_id']);
    }

    public function test_enforces_max_20_views_per_table_and_strict_state_validation(): void
    {
        for ($i = 1; $i <= UserTableView::MAX_VIEWS_PER_TABLE; $i++) {
            $view = new UserTableView;
            $view->user_id = $this->purchasingA->id;
            $view->fill([
                'table_key' => 'purchasing.purchase_orders',
                'scope' => UserTableView::SCOPE_PERSONAL,
                'name' => "View {$i}",
                'is_default' => false,
                'state' => ['page_length' => 25],
            ]);
            $view->save();
        }

        // 21st view fails with 422
        $this->actingAs($this->purchasingA)
            ->postJson('/table-views/purchasing.purchase_orders', [
                'name' => 'View 21 Overflow',
                'state' => ['page_length' => 25],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        // Invalid states for purchasingB (who has 0 views)
        $invalidPayloads = [
            'unknown state key' => ['state' => ['evil_script' => 'alert(1)']],
            'unknown column in order' => ['state' => ['columns_order' => ['po_number', 'password']]],
            'hiding required column' => ['state' => ['columns_visible' => ['supplier_name', 'actions']]],
            'width below 48' => ['state' => ['columns_widths' => ['po_number' => 20]]],
            'width above 1200' => ['state' => ['columns_widths' => ['po_number' => 2400]]],
            'more than 2 pinned_left' => ['state' => ['pinned_left' => ['po_number', 'supplier_name', 'status']]],
            'pinning locked-right actions' => ['state' => ['pinned_left' => ['actions']]],
            'invalid page_length' => ['state' => ['page_length' => 33]],
            'more than 3 sort cols' => ['state' => ['sort' => [
                ['col' => 'po_number', 'dir' => 'asc'],
                ['col' => 'supplier_name', 'dir' => 'asc'],
                ['col' => 'status', 'dir' => 'asc'],
                ['col' => 'total_idr', 'dir' => 'desc'],
            ]]],
            'ratio below 5' => ['state' => ['mmt_split_ratio' => 4]],
            'ratio above 95' => ['state' => ['mmt_split_ratio' => 96]],
            'invalid orientation' => ['state' => ['mmt_orientation' => 'diagonal']],
            'null byte in filter' => ['state' => ['qbe_filters' => ['po_number' => ['op' => 'contains', 'val' => "PO\0bad"]]]],
            'disallowed operator for enum' => ['state' => ['qbe_filters' => ['status' => ['op' => 'gt', 'val' => 'active']]]],
            'invalid enum value' => ['state' => ['qbe_filters' => ['status' => ['op' => 'eq', 'val' => 'nonexistent_status']]]],
            'disallowed operator for number' => ['state' => ['qbe_filters' => ['total_idr' => ['op' => 'contains', 'val' => '100']]]],
            'non-numeric total_idr value' => ['state' => ['qbe_filters' => ['total_idr' => ['op' => 'gte', 'val' => 'not-a-number']]]],
            'invalid calendar date' => ['state' => ['qbe_filters' => ['estimated_arrival' => ['op' => 'eq', 'val' => '2026-02-31']]]],
            'oversized state (>16 KiB)' => ['state' => [
                'qbe_filters' => [
                    'po_number' => ['op' => 'in', 'values' => array_map(static fn (int $n): string => str_repeat('A', 190).$n, range(1, 100))],
                ],
            ]],
        ];

        foreach ($invalidPayloads as $case => $body) {
            $this->actingAs($this->purchasingB)
                ->postJson('/table-views/purchasing.purchase_orders', array_merge(['name' => 'Bad '.$case], $body))
                ->assertUnprocessable();
        }

        // The widened MMT resize range (5..95%) is accepted at both edges and persisted as-is.
        foreach ([UserTableView::MIN_MMT_SPLIT_RATIO, UserTableView::MAX_MMT_SPLIT_RATIO] as $ratio) {
            $this->actingAs($this->purchasingB)
                ->postJson('/table-views/purchasing.purchase_orders', [
                    'name' => 'Split '.$ratio,
                    'state' => ['mmt_split_ratio' => $ratio],
                ])
                ->assertCreated()
                ->assertJsonPath('data.state.mmt_split_ratio', $ratio);
        }
    }

    public function test_control_chars_in_name_empty_qbe_json_object_read_sanitization_and_deactivated_user_guards(): void
    {
        // Control characters in view name are rejected on create
        $this->actingAs($this->purchasingB)
            ->postJson('/table-views/purchasing.purchase_orders', [
                'name' => "Bad\nName",
                'state' => ['page_length' => 25],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        // Empty qbe_filters serializes as JSON object `{}` (never `[]`) on the wire
        $created = $this->actingAs($this->purchasingB)
            ->postJson('/table-views/purchasing.purchase_orders', [
                'name' => 'Clean Empty Filters',
                'state' => [
                    'page_length' => 25,
                    'qbe_filters' => [],
                ],
            ])
            ->assertCreated();

        $this->assertStringContainsString('"qbe_filters":{}', $created->getContent());

        // Control characters rejected on update as well
        $viewId = $created->json('data.id');
        $this->actingAs($this->purchasingB)
            ->patchJson("/table-views/{$viewId}", ['name' => "Evil\r\nHeader"])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        // Defensive read sanitization strips malformed QBE criteria stored directly in DB
        $corrupted = new UserTableView;
        $corrupted->user_id = $this->purchasingB->id;
        $corrupted->fill([
            'table_key' => 'purchasing.purchase_orders',
            'scope' => UserTableView::SCOPE_PERSONAL,
            'name' => 'Corrupted Filter Row',
            'is_default' => false,
            'state' => [
                'page_length' => 25,
                'qbe_filters' => [
                    'status' => ['op' => 'eq', 'val' => 'injected_bad_status'],
                    'total_idr' => ['op' => 'contains', 'val' => 'drop table'],
                    'po_number' => ['op' => 'contains', 'val' => 'PO/2026'],
                ],
            ],
        ]);
        $corrupted->save();

        $list = $this->actingAs($this->purchasingB)
            ->getJson('/table-views/purchasing.purchase_orders')
            ->assertOk();

        $corruptedRow = collect($list->json('personal'))->firstWhere('name', 'Corrupted Filter Row');
        $this->assertSame(['po_number' => ['op' => 'contains', 'val' => 'PO/2026']], $corruptedRow['state']['qbe_filters']);

        // Deactivated purchasing user is rejected at auth middleware (401) and denied by TableViewRegistry
        $deactivated = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->assertFalse(TableViewRegistry::canAccess($deactivated, 'purchasing.purchase_orders'));
        $this->actingAs($deactivated)
            ->getJson('/table-views/purchasing.purchase_orders')
            ->assertUnauthorized();
    }
}
