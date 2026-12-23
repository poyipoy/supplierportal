<?php

namespace Tests\Feature\Grid;

use App\Models\Department;
use App\Models\Employee;
use App\Models\HsCodeRule;
use App\Models\MasterDataAuditLog;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterDataInlineEditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $purchasing;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->purchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->finance = User::factory()->create([
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
    }

    public function test_material_masters_batch_save_preserves_metadata_writes_audit_and_enforces_version_and_aliases(): void
    {
        $material = MaterialMaster::create([
            'material_code' => 'LEGACY-MAT-1',
            'normalized_code' => 'LEGACY-MAT-1',
            'raw_category' => 'Tool Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_UNKNOWN,
            'is_active' => true,
            'source_file' => 'master.xlsx',
            'source_sheet' => 'ImportSheet',
            'source_row' => 14,
            'hs_source_ref' => 'REF-99',
        ]);
        $material->aliases()->create([
            'alias' => 'MAT-ALIAS',
            'normalized_alias' => 'MAT-ALIAS',
        ]);

        $gridData = $this->actingAs($this->admin)
            ->getJson(route('admin.material-masters.grid-data', ['per_page' => 50]))
            ->assertOk()
            ->json('data');

        $row = collect($gridData)->firstWhere('id', (string) $material->id);
        $this->assertNotNull($row);
        $this->assertTrue($row['meta']['inline']['editable']);
        $version = $row['meta']['inline']['version'];
        $this->assertSame(
            MaterialMaster::HS_CATEGORY_ALLOY,
            $row['meta']['inline']['extra_options']['hs_category'][0]['value'] ?? null,
        );

        // Purchasing user can also batch save via purchasing.master-data route.
        $response = $this->actingAs($this->purchasing)
            ->patchJson(route('purchasing.master-data.material-masters.inline-update'), [
                'rows' => [[
                    'id' => (string) $material->id,
                    'version' => $version,
                    'changes' => [
                        'material_code' => '  new-mat-01  ',
                        'raw_category' => '  Stainless Bar  ',
                        'hs_category' => MaterialMaster::HS_CATEGORY_CARBON_ROUND_BAR,
                        'density_profile' => MaterialMaster::DENSITY_ALUMINIUM,
                        'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
                        'status' => 'inactive',
                    ],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'saved');

        $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $cacheControl);

        $fresh = $material->fresh();
        $this->assertSame('new-mat-01', $fresh->material_code);
        $this->assertSame('NEW-MAT-01', $fresh->normalized_code);
        $this->assertSame('Stainless Bar', $fresh->raw_category);
        $this->assertSame(MaterialMaster::HS_CATEGORY_CARBON_ROUND_BAR, $fresh->hs_category);
        $this->assertSame(MaterialMaster::DENSITY_ALUMINIUM, $fresh->density_profile);
        $this->assertSame(MaterialMaster::MANUFACTURER_DAIDO, $fresh->manufacturer_scope);
        $this->assertFalse($fresh->is_active);
        // Preserved uneditable metadata & aliases.
        $this->assertSame('master.xlsx', $fresh->source_file);
        $this->assertSame('ImportSheet', $fresh->source_sheet);
        $this->assertSame(14, $fresh->source_row);
        $this->assertSame('REF-99', $fresh->hs_source_ref);
        $this->assertDatabaseHas('material_aliases', ['material_master_id' => $fresh->id, 'normalized_alias' => 'MAT-ALIAS']);
        $this->assertDatabaseHas('master_data_audit_logs', [
            'entity_type' => MasterDataAuditLog::ENTITY_MATERIAL,
            'entity_id' => $fresh->id,
            'action' => MasterDataAuditLog::UPDATED,
            'actor_id' => $this->purchasing->id,
        ]);

        // Stale version token triggers 409 conflict with current_row.
        $this->actingAs($this->admin)
            ->patchJson(route('admin.material-masters.inline-update'), [
                'rows' => [[
                    'id' => (string) $material->id,
                    'version' => $version,
                    'changes' => ['raw_category' => 'Stale Update'],
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.current_row.id', (string) $material->id);

        // Collision with alias maps error onto material_code.
        $freshVersion = $response->json('results.0.row.meta.inline.version');
        $this->actingAs($this->admin)
            ->patchJson(route('admin.material-masters.inline-update'), [
                'rows' => [[
                    'id' => (string) $material->id,
                    'version' => $freshVersion,
                    'changes' => ['material_code' => 'mat-alias'],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('results.0.status', 'validation_error')
            ->assertJsonStructure(['results' => [['errors' => ['material_code']]]]);

        // Status-only change records STATUS_CHANGED and forbidden role is rejected.
        $this->actingAs($this->admin)
            ->patchJson(route('admin.material-masters.inline-update'), [
                'rows' => [[
                    'id' => (string) $material->id,
                    'version' => $freshVersion,
                    'changes' => ['status' => 'active'],
                ]],
            ])
            ->assertOk();
        $this->assertDatabaseHas('master_data_audit_logs', [
            'entity_type' => MasterDataAuditLog::ENTITY_MATERIAL,
            'entity_id' => $material->id,
            'action' => MasterDataAuditLog::STATUS_CHANGED,
            'actor_id' => $this->admin->id,
        ]);

        $this->actingAs($this->finance)
            ->patchJson(route('admin.material-masters.inline-update'), [
                'rows' => [[
                    'id' => (string) $material->id,
                    'version' => $freshVersion,
                    'changes' => ['raw_category' => 'Nope'],
                ]],
            ])
            ->assertForbidden();
    }

    public function test_hs_code_rules_inline_edit_canonicalizes_preserves_conditions_and_guards_activation_conflicts(): void
    {
        $conditions = ['d_outer' => ['min' => 10, 'max' => 50, 'min_inclusive' => true, 'max_inclusive' => true]];

        $blockingActive = HsCodeRule::create([
            'rule_key' => 'rule-blocking-active',
            'hs_code' => '7228.30.10',
            'material_category' => MaterialMaster::HS_CATEGORY_ALLOY_ROUND_BAR_ROLLED,
            'shape' => PrItem::SHAPE_ROUND,
            'conditions' => $conditions,
            'priority' => 5,
            'status' => HsCodeRule::STATUS_ACTIVE,
            'source_refs' => [['file' => 'tariff.xlsx', 'entries' => [2]]],
            'notes' => 'Blocking reference',
        ]);

        $conflictRule = HsCodeRule::create([
            'rule_key' => 'rule-conflict-target',
            'hs_code' => '7228.30.20',
            'material_category' => MaterialMaster::HS_CATEGORY_ALLOY_ROUND_BAR_ROLLED,
            'shape' => PrItem::SHAPE_ROUND,
            'conditions' => $conditions,
            'priority' => 10,
            'status' => HsCodeRule::STATUS_CONFLICT,
            'source_refs' => [['file' => 'tariff.xlsx', 'entries' => [7]]],
            'notes' => 'Preserved note',
        ]);

        $rows = $this->actingAs($this->admin)
            ->getJson(route('admin.hs-code-rules.grid-data', ['per_page' => 50]))
            ->assertOk()
            ->json('data');

        $row = collect($rows)->firstWhere('id', (string) $conflictRule->id);
        $this->assertNotNull($row);
        $this->assertSame(
            HsCodeRule::STATUS_CONFLICT,
            $row['meta']['inline']['extra_options']['status'][0]['value'] ?? null,
        );
        $version = $row['meta']['inline']['version'];

        // Editing hs_code (with 8-digit canonicalization) while leaving status untouched keeps conflict status & notes.
        $res1 = $this->actingAs($this->purchasing)
            ->patchJson(route('purchasing.master-data.hs-code-rules.inline-update'), [
                'rows' => [[
                    'id' => (string) $conflictRule->id,
                    'version' => $version,
                    'changes' => [
                        'hs_code' => '72283090',
                        'priority' => '5',
                    ],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'saved');

        $fresh = $conflictRule->fresh();
        $this->assertSame('7228.30.90', $fresh->hs_code);
        $this->assertSame(5, $fresh->priority);
        $this->assertSame(HsCodeRule::STATUS_CONFLICT, $fresh->status);
        $this->assertEquals($conditions, $fresh->conditions);
        $this->assertSame('Preserved note', $fresh->notes);
        $this->assertSame('rule-conflict-target', $fresh->rule_key);

        // User cannot set status to 'conflict' directly.
        $v2 = $res1->json('results.0.row.meta.inline.version');
        $this->actingAs($this->admin)
            ->patchJson(route('admin.hs-code-rules.inline-update'), [
                'rows' => [[
                    'id' => (string) $conflictRule->id,
                    'version' => $v2,
                    'changes' => ['status' => HsCodeRule::STATUS_CONFLICT],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['results' => [['errors' => ['status']]]]);

        // Attempting to activate with same priority & overlapping different HS code fails on 'status'.
        $this->actingAs($this->admin)
            ->patchJson(route('admin.hs-code-rules.inline-update'), [
                'rows' => [[
                    'id' => (string) $conflictRule->id,
                    'version' => $v2,
                    'changes' => ['status' => HsCodeRule::STATUS_ACTIVE],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['results' => [['errors' => ['status']]]]);

        // Changing priority away + activating succeeds while invalid priority rejected cleanly.
        $this->actingAs($this->admin)
            ->patchJson(route('admin.hs-code-rules.inline-update'), [
                'rows' => [[
                    'id' => (string) $conflictRule->id,
                    'version' => $v2,
                    'changes' => ['priority' => '70000'],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['results' => [['errors' => ['priority']]]]);

        $resActive = $this->actingAs($this->admin)
            ->patchJson(route('admin.hs-code-rules.inline-update'), [
                'rows' => [[
                    'id' => (string) $conflictRule->id,
                    'version' => $v2,
                    'changes' => [
                        'priority' => 25,
                        'status' => HsCodeRule::STATUS_ACTIVE,
                    ],
                ]],
            ])
            ->assertOk();

        $this->assertSame(HsCodeRule::STATUS_ACTIVE, $conflictRule->fresh()->status);
        $this->assertSame(25, $conflictRule->fresh()->priority);

        // Stale token on blockingActive yields 409.
        $this->actingAs($this->admin)
            ->patchJson(route('admin.hs-code-rules.inline-update'), [
                'rows' => [[
                    'id' => (string) $blockingActive->id,
                    'version' => 'stale-token-0000',
                    'changes' => ['priority' => 30],
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.current_row.id', (string) $blockingActive->id);

        $this->assertNotNull($resActive->json('results.0.row.meta.inline.version'));
    }

    public function test_departments_partial_batch_preserves_invalid_head_when_untouched_and_blocks_deactivation_with_active_members(): void
    {
        $invalidHeadUser = User::factory()->create([
            'role' => 'employee',
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $deptLegacy = Department::create([
            'name' => 'Legacy Dept',
            'dept_head_approval_mode' => Department::DEPT_HEAD_MODE_REQUIRED,
            'is_active' => true,
        ]);
        $invalidHeadEmp = Employee::create([
            'user_id' => $invalidHeadUser->id,
            'name' => 'Inactive Head',
            'department_id' => $deptLegacy->id,
            'department' => 'Legacy Dept',
            'bank_name' => 'BCA',
            'account_number' => '111222333',
            'account_holder_name' => 'Inactive Head',
            'is_active' => false,
        ]);
        $deptLegacy->update(['head_employee_id' => $invalidHeadEmp->id]);

        $deptActiveMembers = Department::create([
            'name' => 'Production Line',
            'is_active' => true,
        ]);
        $eligibleUser = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $eligibleHead = Employee::create([
            'user_id' => $eligibleUser->id,
            'name' => 'Eligible Head',
            'department_id' => $deptActiveMembers->id,
            'department' => 'Production Line',
            'bank_name' => 'BCA',
            'account_number' => '444555666',
            'account_holder_name' => 'Eligible Head',
            'is_active' => true,
        ]);

        $rows = $this->actingAs($this->finance)
            ->getJson(route('finance.departments.grid-data', ['per_page' => 50]))
            ->assertOk()
            ->json('data');

        $rowLegacy = collect($rows)->firstWhere('id', $deptLegacy->hash);
        $rowProd = collect($rows)->firstWhere('id', $deptActiveMembers->hash);
        $this->assertNotNull($rowLegacy);
        $this->assertNotNull($rowProd);
        $this->assertSame(
            $invalidHeadEmp->hash,
            $rowLegacy['meta']['inline']['extra_options']['head_name'][0]['value'] ?? null,
        );

        // Partial batch: rowLegacy rename succeeds (preserving invalid head + mode);
        // rowProd atomic failure on deactivation rolls back its rename cleanly -> 207 Multi-Status.
        $partial = $this->actingAs($this->finance)
            ->patchJson(route('finance.departments.inline-update'), [
                'rows' => [
                    [
                        'id' => $deptLegacy->hash,
                        'version' => $rowLegacy['meta']['inline']['version'],
                        'changes' => ['name' => 'Legacy Ops'],
                    ],
                    [
                        'id' => $deptActiveMembers->hash,
                        'version' => $rowProd['meta']['inline']['version'],
                        'changes' => [
                            'name' => 'Should Rollback',
                            'status' => 'inactive',
                        ],
                    ],
                ],
            ])
            ->assertStatus(207);

        $this->assertSame('saved', $partial->json('results.0.status'));
        $this->assertSame('validation_error', $partial->json('results.1.status'));
        $this->assertArrayHasKey('status', $partial->json('results.1.errors'));

        $deptLegacyFresh = $deptLegacy->fresh();
        $this->assertSame('Legacy Ops', $deptLegacyFresh->name);
        $this->assertSame($invalidHeadEmp->id, $deptLegacyFresh->head_employee_id);
        $this->assertSame(Department::DEPT_HEAD_MODE_REQUIRED, $deptLegacyFresh->dept_head_approval_mode);
        // Verify atomic rollback on rowProd.
        $this->assertSame('Production Line', $deptActiveMembers->fresh()->name);
        $this->assertTrue($deptActiveMembers->fresh()->is_active);

        // Assigning eligible head works via hashid, while GA role gets 403.
        $vLegacy = $partial->json('results.0.row.meta.inline.version');
        $this->actingAs($this->purchasing)
            ->patchJson(route('purchasing.master-data.departments.inline-update'), [
                'rows' => [[
                    'id' => $deptLegacy->hash,
                    'version' => $vLegacy,
                    'changes' => ['head_name' => $eligibleHead->hash],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'saved');

        $this->assertSame($eligibleHead->id, $deptLegacy->fresh()->head_employee_id);

        $gaUser = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $this->actingAs($gaUser)
            ->patchJson(route('finance.departments.inline-update'), [
                'rows' => [[
                    'id' => $deptLegacy->hash,
                    'version' => $vLegacy,
                    'changes' => ['name' => 'Blocked'],
                ]],
            ])
            ->assertForbidden();
    }

    public function test_purchasing_periods_inline_edit_handles_annual_scope_duplicate_guard_and_version_conflict(): void
    {
        $annual = Period::create([
            'name' => 'Annual 2026',
            'month' => null,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $monthly = Period::create([
            'name' => 'March 2026',
            'month' => 3,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);

        $rows = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.periods.grid-data', ['per_page' => 50]))
            ->assertOk()
            ->json('data');

        $rowAnnual = collect($rows)->firstWhere('id', (string) $annual->id);
        $rowMonthly = collect($rows)->firstWhere('id', (string) $monthly->id);
        $this->assertNotNull($rowAnnual);
        $this->assertNull($rowAnnual['cells']['month']['raw']);
        $this->assertSame('annual', $rowAnnual['meta']['inline']['values']['month']);

        // Duplicate annual check rejects switching monthly row into 2026 annual.
        $this->actingAs($this->purchasing)
            ->patchJson(route('purchasing.periods.inline-update'), [
                'rows' => [[
                    'id' => (string) $monthly->id,
                    'version' => $rowMonthly['meta']['inline']['version'],
                    'changes' => ['month' => 'annual'],
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['results' => [['errors' => ['month']]]]);

        // Blank name falls back to Period {year}, valid month switch and close succeed.
        $res = $this->actingAs($this->purchasing)
            ->patchJson(route('purchasing.periods.inline-update'), [
                'rows' => [[
                    'id' => (string) $monthly->id,
                    'version' => $rowMonthly['meta']['inline']['version'],
                    'changes' => [
                        'name' => '   ',
                        'month' => '4',
                        'year' => 2027,
                        'status' => 'closed',
                    ],
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'saved');

        $fresh = $monthly->fresh();
        $this->assertSame('Period 2027', $fresh->name);
        $this->assertSame(4, $fresh->month);
        $this->assertSame(2027, $fresh->year);
        $this->assertSame('closed', $fresh->status);

        // Admin cannot hit purchasing.periods.inline-update.
        $this->actingAs($this->admin)
            ->patchJson(route('purchasing.periods.inline-update'), [
                'rows' => [[
                    'id' => (string) $annual->id,
                    'version' => $rowAnnual['meta']['inline']['version'],
                    'changes' => ['status' => 'closed'],
                ]],
            ])
            ->assertForbidden();

        // Stale version returns 409 with current_row.
        $this->actingAs($this->purchasing)
            ->patchJson(route('purchasing.periods.inline-update'), [
                'rows' => [[
                    'id' => (string) $monthly->id,
                    'version' => $rowMonthly['meta']['inline']['version'],
                    'changes' => ['status' => 'open'],
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('results.0.status', 'conflict')
            ->assertJsonPath('results.0.current_row.id', (string) $monthly->id);

        $this->assertNotNull($res->json('results.0.row.meta.inline.version'));
    }
}
