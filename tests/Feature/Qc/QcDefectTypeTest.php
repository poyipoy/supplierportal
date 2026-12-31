<?php

namespace Tests\Feature\Qc;

use App\Enums\QcDefectType;
use App\Exports\InspectionsExport;
use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\QcItem;
use App\Models\Shipment;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Export\ExportOptions;
use App\Support\Procurement\ClaimDraftBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\QcInspectionFixtures;
use Tests\TestCase;

/**
 * Every NG material says what kind of defect it has. The type is chosen by QC, checked by the server, and read
 * again in the inspection report, the claim, the export, the PDF and the dashboard.
 */
class QcDefectTypeTest extends TestCase
{
    use QcInspectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->setUpQcUsers();
    }

    public function test_each_ng_material_is_saved_with_its_defect_type(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/400', $this->qcMaterials(3));

        $this->submit($po, $shipment, $items, [
            // An OK material has no defect, whatever a tampered form says.
            0 => ['defect_code' => 'surface'],
            1 => ['status' => 'ng', 'defect_code' => 'surface'],
            2 => ['status' => 'ng', 'defect_code' => 'other', 'notes' => 'Oil stain that does not wipe off'],
        ])->assertOk();

        $this->assertSame([null, 'surface', 'other'], QcItem::orderBy('id')->pluck('defect_code')->all());
    }

    public function test_an_ng_material_without_a_known_type_is_refused_on_its_line(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/401', $this->qcMaterials(2));
        $refused = [
            'missing' => [],
            'null' => ['defect_code' => null],
            'empty' => ['defect_code' => ''],
            'unknown' => ['defect_code' => 'scratch'],
            'another case' => ['defect_code' => 'SURFACE'],
            'zero' => ['defect_code' => 0],
            'boolean' => ['defect_code' => true],
            'a list' => ['defect_code' => ['surface']],
        ];

        foreach ($refused as $name => $input) {
            $response = $this->submit($po, $shipment, $items, [1 => ['status' => 'ng', ...$input]]);

            $this->assertSame(422, $response->status(), $name);
            $this->assertSame(['items.1.defect_code' => ['Line 2: Select the defect type.']], $response->json('errors'), $name);
        }

        $this->assertSame(0, QcInspection::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_the_type_other_needs_a_note_and_the_named_types_do_not(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/402', $this->qcMaterials(2));

        foreach ([null, '', '   '] as $note) {
            $this->submit($po, $shipment, $items, [0 => ['status' => 'ng', 'defect_code' => 'other', 'notes' => $note]])
                ->assertStatus(422)
                ->assertJsonPath('errors', ['items.0.notes' => ['Line 1: Describe the defect in the notes, because the type is Other.']]);
        }
        $this->assertSame(0, QcInspection::count());

        $this->submit($po, $shipment, $items, [0 => ['status' => 'ng', 'defect_code' => 'rust', 'notes' => null]])->assertOk();
        $this->assertSame('rust', QcItem::orderBy('id')->value('defect_code'));
    }

    public function test_the_refusal_follows_the_language_of_the_inspector(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/403', $this->qcMaterials(2));
        $this->useIndonesian($this->qc);

        $this->submit($po, $shipment, $items, [
            0 => ['status' => 'ng', 'defect_code' => 'other'],
            1 => ['status' => 'ng'],
        ])->assertStatus(422)->assertJsonPath('errors', [
            'items.0.notes' => ['Baris 1: Jelaskan cacatnya di catatan, karena jenisnya Lainnya.'],
            'items.1.defect_code' => ['Baris 2: Pilih jenis cacat.'],
        ]);
    }

    public function test_the_database_keeps_a_defect_type_off_an_ok_material(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/404', $this->qcMaterials(1));
        $inspection = $this->inspectionFor($po, $shipment, $items);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('qc_items_defect_ng_chk');
        DB::table('qc_items')->where('inspection_id', $inspection->id)->update(['defect_code' => 'rust']);
    }

    public function test_every_type_is_named_in_both_languages_and_a_retired_one_stays_readable(): void
    {
        $codes = array_column(QcDefectType::cases(), 'value');
        $this->assertSame('other', end($codes), 'the open type comes last');
        $this->assertLessThanOrEqual(32, max(array_map('strlen', $codes)), 'fits the column');

        foreach (['en', 'id'] as $locale) {
            $names = trans('qc.defect_types', [], $locale);
            $this->assertSame($codes, array_keys($names), $locale);
            $this->assertSame(array_values($names), array_unique(array_values($names)), $locale);
            $this->assertSame(array_values($names), array_map(fn (QcDefectType $type): string => $type->label($locale), QcDefectType::cases()));
        }

        $this->assertSame('Karat', QcDefectType::labelFor('rust', 'id'));
        // A type taken off the list later still shows on the inspections that used it.
        $this->assertSame('retired_type', QcDefectType::labelFor('retired_type'));
        $this->assertNull(QcDefectType::labelFor(null));
        $this->assertNull(QcDefectType::labelFor(''));
    }

    public function test_the_inspection_report_names_the_defect_of_each_ng_material(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/405', $this->qcMaterials(4));
        $inspection = $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'defect_code' => 'rust'],
            // Saved before defect types existed.
            2 => ['status' => 'ng'],
            3 => ['status' => 'ng', 'defect_code' => 'bent'],
        ]);

        $grid = $this->reportGrid($inspection);
        $this->assertSame(
            [['rust', 'Rust'], [null, '—'], [null, 'Not recorded'], ['bent', 'Bent or not flat']],
            array_map(fn (array $row): array => [$row['cells']['defect']['raw'], $row['cells']['defect']['formatted']], $grid['initialRows']),
        );
        $columns = array_column($grid['columns'], null, 'field');
        $this->assertSame('defect', array_keys($columns)[array_search('result', array_keys($columns), true) + 1], 'the reason stands beside the result');
        $this->assertSame('Defect Type', $columns['defect']['headerName']);
        // Only the types in this inspection, in the order of the list QC chooses from.
        $this->assertSame([['value' => 'bent', 'label' => 'Bent or not flat'], ['value' => 'rust', 'label' => 'Rust']], $columns['defect']['filterOptions']);

        $this->useIndonesian($this->qc);
        $grid = $this->reportGrid($inspection);
        $this->assertSame(['Karat', '—', 'Tidak dicatat', 'Bengkok atau tidak rata'], array_column(array_column(array_column($grid['initialRows'], 'cells'), 'defect'), 'formatted'));
    }

    public function test_an_inspection_without_ng_has_no_defect_column(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/406', $this->qcMaterials(2));

        $grid = $this->reportGrid($this->inspectionFor($po, $shipment, $items));

        $this->assertNotContains('defect', array_column($grid['columns'], 'field'));
    }

    public function test_the_claim_names_the_defect_to_purchasing_and_to_the_supplier(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/407', $this->qcMaterials(3));
        $inspection = $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'defect_code' => 'surface', 'notes' => 'Crack on one end'],
            1 => ['status' => 'ng'],
        ]);

        $create = $this->actingAs($this->purchasing)->get(route('purchasing.claims.create', $inspection))->assertOk();
        $claim = $this->claimFor($inspection);
        $pages = [
            'create' => $create,
            'purchasing' => $this->actingAs($this->purchasing)->get(route('purchasing.claims.show', $claim))->assertOk(),
            'supplier' => $this->actingAs($this->supplier)->get(route('supplier.claims.show', $claim))->assertOk(),
        ];
        foreach ($pages as $name => $page) {
            $table = $this->comparisonText($page);
            $this->assertStringContainsString('1. SKD11-1 · Round Defect Type: Surface defect QC note: Crack on one end', $table, $name);
            $this->assertStringContainsString('2. S45C-2 · Flat Defect Type: Not recorded', $table, $name);
        }

        $this->useIndonesian($this->supplier);
        $table = $this->comparisonText($this->actingAs($this->supplier)->get(route('supplier.claims.show', $claim))->assertOk());
        $this->assertStringContainsString('Jenis Cacat: Cacat permukaan', $table);
        $this->assertStringContainsString('Jenis Cacat: Tidak dicatat', $table);
    }

    public function test_the_claim_draft_states_the_defect_in_english_and_only_when_qc_chose_one(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/408', $this->qcMaterials(2));
        $inspection = $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'defect_code' => 'hardness_composition'],
            1 => ['status' => 'ng'],
        ]);
        $loaded = QcInspection::with(['purchaseOrder', ...ClaimDraftBuilder::relations()])->findOrFail($inspection->id);
        app()->setLocale('id');

        $draft = ClaimDraftBuilder::draft($loaded);

        $this->assertStringContainsString("1. SKD11-1 (Round)\nDefect type: Hardness or composition\n- Outer D.: ", $draft);
        $this->assertStringContainsString("2. S45C-2 (Flat)\n- Thickness: ", $draft);
        $this->assertSame(1, substr_count($draft, 'Defect type'));
    }

    public function test_the_export_names_the_defect_and_marks_ok_rows_with_a_dash(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/409', $this->qcMaterials(3));
        $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'defect_code' => 'transit_damage'],
            1 => ['status' => 'ng'],
        ]);

        $export = new InspectionsExport;
        $export->applyOptions(new ExportOptions(['po_number', 'material', 'item_status', 'defect_type'], 'xlsx', 'qc'));

        $this->assertSame(['Purchase Order', 'Material', 'Item Status', 'Defect Type'], $export->headings());
        $this->assertSame(
            [['SKD11-1', 'NG', 'Damaged in transit'], ['S45C-2', 'NG', 'Not recorded'], ['SKD11-3', 'OK', '-']],
            $export->query()->get()->map(fn (QcItem $item): array => array_slice($export->map($item), 1))->all(),
        );
    }

    public function test_the_printed_report_carries_the_defect_in_english(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/410', $this->qcMaterials(3));
        $inspection = $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'defect_code' => 'wrong_label'],
            1 => ['status' => 'ng'],
        ]);
        $render = function (string $locale) use ($inspection): string {
            app()->setLocale($locale);

            return view('pdf.qc-inspection-pdf', ['inspection' => $inspection->fresh()])->render();
        };

        $english = $render('en');
        $this->assertSame(1, substr_count($english, '<div class="cell-line">Defect: Wrong label</div>'));
        $this->assertSame(1, substr_count($english, 'Defect:'), 'an older inspection prints as before');
        $this->assertSame($english, $render('id'), 'the form is always English');
    }

    public function test_the_dashboard_ranks_the_defect_types_by_ng_pieces(): void
    {
        $today = BusinessTime::today();
        $recent = ['inspected_at' => BusinessTime::toStorage($today->setTime(1, 0))];
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/411', $this->qcMaterials(5));
        $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'defect_code' => 'surface', 'good_qty' => 1, 'ng_qty' => 3],
            1 => ['status' => 'ng', 'defect_code' => 'rust', 'good_qty' => 0, 'ng_qty' => 5],
            2 => ['status' => 'ng', 'defect_code' => 'surface', 'good_qty' => 0, 'ng_qty' => 4],
            // Counted as NG, but no type was recorded.
            3 => ['status' => 'ng', 'good_qty' => 0, 'ng_qty' => 6],
            4 => ['good_qty' => 9, 'ng_qty' => 0],
        ], $recent);
        $left = ['status' => 'ng', 'defect_code' => 'bent', 'good_qty' => 0, 'ng_qty' => 90];
        [$oldPo, $oldShipment, $oldItems] = $this->arrivedPurchaseOrder('PO/10/2026/412', $this->qcMaterials(1));
        $this->inspectionFor($oldPo, $oldShipment, $oldItems, [0 => $left], ['inspected_at' => BusinessTime::toStorage($today->startOfMonth()->subMonthsNoOverflow(6))]);
        [$deletedPo, $deletedShipment, $deletedItems] = $this->arrivedPurchaseOrder('PO/10/2026/413', $this->qcMaterials(1));
        $this->inspectionFor($deletedPo, $deletedShipment, $deletedItems, [0 => $left], $recent)->delete();

        $overview = $this->actingAs($this->qc)->getJson(route('qc.analytics.defect-overview'))->assertOk();

        $this->assertSame([
            ['code' => 'surface', 'label' => 'Surface defect', 'ng_qty' => 7, 'material_count' => 2, 'share_pct' => 58.33],
            ['code' => 'rust', 'label' => 'Rust', 'ng_qty' => 5, 'material_count' => 1, 'share_pct' => 41.67],
        ], $overview->json('data.defect_types'));
        $overview->assertJsonPath('meta.scope.typed_ng_qty', 12)->assertJsonPath('meta.scope.total_ng_qty', 18);

        $this->useIndonesian($this->qc);
        $this->actingAs($this->qc)->getJson(route('qc.analytics.defect-overview'))->assertOk()
            ->assertJsonPath('data.defect_types.0.label', 'Cacat permukaan');
    }

    /**
     * The entry form as QC sends it, with one photo for every NG line.
     *
     * @param  array<int, array<string, mixed>>  $results  submitted fields by line index; the rest stay OK
     */
    private function submit(PurchaseOrder $po, Shipment $shipment, iterable $prItems, array $results): TestResponse
    {
        $payload = $this->inspectionPayload($shipment, $prItems);
        foreach ($results as $index => $fields) {
            $payload['items'][$index] = [...$payload['items'][$index], ...$fields];
            if (($fields['status'] ?? null) === 'ng') {
                $payload['attachments'][$index] = [UploadedFile::fake()->image("line-$index.jpg", 40, 40)];
            }
        }

        return $this->actingAs($this->qc)->post(route('qc.inspections.store', $po), $payload, ['Accept' => 'application/json']);
    }

    /** @return array<string, mixed> */
    private function reportGrid(QcInspection $inspection): array
    {
        $html = $this->actingAs($this->qc)->get(route('qc.inspections.show', $inspection))->assertOk()->getContent();

        return $this->gridConfig($html, 'qcInspectionItemsGrid');
    }

    private function claimFor(QcInspection $inspection): MaterialClaim
    {
        return MaterialClaim::create([
            'inspection_id' => $inspection->id,
            'po_id' => $inspection->po_id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->supplier->id,
            'status' => 'pending',
            'description' => 'NG claim',
            'resolution_expected' => 'Replace',
            'deadline' => now()->addWeek()->toDateString(),
        ]);
    }

    private function useIndonesian(User $user): void
    {
        $user->preference()->create([...config('user_preferences.defaults'), 'locale' => 'id']);
    }

    private function comparisonText(TestResponse $response): string
    {
        $this->assertSame(1, preg_match('/<table[^>]*data-claim-comparison[^>]*>(.*?)<\/table>/s', $response->getContent(), $match), 'one comparison table');

        return trim(html_entity_decode((string) preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $match[1])))));
    }
}
