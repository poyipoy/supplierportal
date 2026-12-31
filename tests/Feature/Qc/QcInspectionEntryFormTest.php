<?php

namespace Tests\Feature\Qc;

use App\Enums\QcDefectType;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Services\FileSecurity\FileInspectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QcInspectionFixtures;
use Tests\TestCase;

/** The inspection entry form: one table for every material, whatever the number of materials. */
class QcInspectionEntryFormTest extends TestCase
{
    use QcInspectionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQcUsers();
    }

    public function test_every_material_is_one_line_of_a_single_table_in_shipment_order(): void
    {
        [$po, $shipment, $prItems] = $this->arrivedPurchaseOrder('PO/10/2026/301', $this->qcMaterials(50));

        $html = $this->form($po, $shipment);

        $this->assertSame(1, preg_match_all('/<table[^>]*data-adasi-matrix/', $html), 'one table, not one per material');
        $this->assertStringNotContainsString('item-card', $html);
        preg_match_all('/name="items\[(\d+)\]\[pr_item_id\]" value="(\d+)"/', $html, $lines);
        $this->assertSame(array_map('strval', range(0, 49)), $lines[1]);
        $this->assertSame($prItems->pluck('id')->map(fn ($id) => (string) $id)->all(), $lines[2], 'every shipped line is on the form once, in shipment order');
        $this->assertSame(50, substr_count($html, 'data-qc-line '));
    }

    public function test_the_table_only_has_columns_for_the_dimensions_these_materials_use(): void
    {
        [$flatPo, $flatShipment] = $this->arrivedPurchaseOrder('PO/10/2026/302', [
            ['material_name' => 'S45C', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200],
        ]);
        $flat = $this->form($flatPo, $flatShipment);
        foreach (['thickness', 'width', 'length', 'weight'] as $dimension) {
            $this->assertStringContainsString('name="items[0][actual_'.$dimension.']"', $flat);
        }
        $this->assertStringNotContainsString(__('qc.copy.outer_dia_mm'), $flat);
        $this->assertStringNotContainsString(__('qc.copy.inner_dia_mm'), $flat);

        [$mixedPo, $mixedShipment] = $this->arrivedPurchaseOrder('PO/10/2026/303', [
            ['material_name' => 'SKD11', 'shape' => 'Round', 'd_outer' => 50, 'length' => 300],
            ['material_name' => 'S45C', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200],
            ['material_name' => 'Unknown bar', 'shape' => null],
        ]);
        $mixed = $this->form($mixedPo, $mixedShipment);
        $this->assertStringContainsString('name="items[0][actual_d_outer]"', $mixed);
        $this->assertStringNotContainsString('name="items[0][actual_thickness]"', $mixed, 'a round bar has no thickness to measure');
        $this->assertStringNotContainsString('name="items[1][actual_d_outer]"', $mixed);
        $this->assertStringNotContainsString('name="items[2][actual_length]"', $mixed);
        $this->assertStringContainsString('name="items[2][actual_weight]"', $mixed);
        $this->assertStringContainsString(__('qc.copy.shape_not_set_notice'), $mixed);
    }

    public function test_dimensions_are_required_and_the_weight_is_optional(): void
    {
        [$po, $shipment] = $this->arrivedPurchaseOrder('PO/10/2026/304', $this->qcMaterials(2));

        $html = $this->form($po, $shipment);

        foreach (['items[0][actual_d_outer]', 'items[0][actual_length]', 'items[1][actual_thickness]', 'items[1][actual_width]', 'items[1][actual_length]'] as $name) {
            $tag = $this->inputTag($html, $name);
            $this->assertStringContainsString(' required', $tag, $name);
            $this->assertStringContainsString('max="999999.9999"', $tag, $name);
        }
        $this->assertStringNotContainsString(' required', $this->inputTag($html, 'items[0][actual_weight]'));
        $this->assertMatchesRegularExpression('/<input[^>]*name="items\[0\]\[status\]"[^>]*value="ok"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="items\[0\]\[status\]"[^>]*value="ng"[^>]*checked/', $html);
    }

    public function test_the_form_compares_the_weight_with_the_offer_the_po_bought(): void
    {
        [$po, $shipment] = $this->arrivedPurchaseOrder('PO/10/2026/319', [
            ['material_name' => 'S45C', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 8, 'offer' => ['offered_weight_per_unit' => 9.6]],
        ]);

        $html = $this->form($po, $shipment);

        $this->assertStringContainsString('data-spec-type="weight" data-val="9.6"', $html);
        $this->assertStringContainsString(__('qc.copy.requested_value', ['value' => '8']), $html);
    }

    public function test_the_form_lists_only_the_lines_of_this_po_in_a_shared_shipment(): void
    {
        [$po, $shipment, $prItems] = $this->arrivedPurchaseOrder('PO/10/2026/305', $this->qcMaterials(2));
        [$otherPo, , $otherItems] = $this->arrivedPurchaseOrder('PO/10/2026/306', $this->qcMaterials(3));
        // The other PO travels in the same shipment, and its lines were added first.
        ShipmentItem::query()->where('purchase_order_id', $po->id)->update(['id' => DB::raw('id + 1000')]);
        ShipmentItem::query()->where('purchase_order_id', $otherPo->id)->update(['shipment_id' => $shipment->id]);

        preg_match_all('/name="items\[(\d+)\]\[pr_item_id\]" value="(\d+)"/', $this->form($po, $shipment), $lines);

        $this->assertSame(['0', '1'], $lines[1]);
        $this->assertSame($prItems->pluck('id')->map(fn ($id) => (string) $id)->all(), $lines[2]);
        $this->assertNotContains((string) $otherItems->first()->id, $lines[2]);
    }

    public function test_a_po_received_without_a_shipment_lists_its_quoted_materials(): void
    {
        [$po, $lines] = $this->quotedPurchaseOrder('PO/10/2026/307', $this->qcMaterials(3));

        $html = $this->actingAs($this->qc)->get(route('qc.inspections.create', $po))->assertOk()->getContent();

        preg_match_all('/name="items\[\d+\]\[pr_item_id\]" value="(\d+)"/', $html, $ids);
        $this->assertSame(array_map(fn (array $line): string => (string) $line[0]->id, $lines), $ids[1]);
        $this->assertStringNotContainsString('name="shipment_id"', $html);
        $this->assertStringContainsString(__('qc.copy.direct_po_delivery'), $html);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_materials(): void
    {
        [$smallPo, $smallShipment] = $this->arrivedPurchaseOrder('PO/10/2026/308', $this->qcMaterials(2));
        [$largePo, $largeShipment] = $this->arrivedPurchaseOrder('PO/10/2026/309', $this->qcMaterials(25));
        $this->form($smallPo, $smallShipment);

        $this->assertSame($this->queriesFor($smallPo, $smallShipment), $this->queriesFor($largePo, $largeShipment));
    }

    public function test_the_photo_limit_on_the_form_is_the_limit_of_the_server(): void
    {
        [$po, $shipment] = $this->arrivedPurchaseOrder('PO/10/2026/310', $this->qcMaterials(1));

        $this->assertSame((int) ini_get('max_file_uploads'), FileInspectionService::maxFilesPerRequest());
        $this->assertSame(FileInspectionService::maxFilesPerRequest(), $this->formConfig($this->form($po, $shipment))['photoLimit']);

        config(['native_file_security.requests.max_files' => 3]);
        $this->assertSame(3, FileInspectionService::maxFilesPerRequest());
        $this->assertSame(3, $this->formConfig($this->form($po, $shipment))['photoLimit']);

        // A budget above what PHP accepts would promise photos that PHP drops without a word.
        config(['native_file_security.requests.max_files' => 100000]);
        $this->assertSame((int) ini_get('max_file_uploads'), FileInspectionService::maxFilesPerRequest());
    }

    public function test_a_refused_inspection_names_the_line_and_keeps_what_was_typed(): void
    {
        [$po, $shipment, $prItems] = $this->arrivedPurchaseOrder('PO/10/2026/311', $this->qcMaterials(2));
        $payload = $this->inspectionPayload($shipment, $prItems);
        $payload['items'][1]['actual_width'] = '';
        $payload['items'][0] = [...$payload['items'][0], 'status' => 'ng', 'actual_length' => '299.5', 'defect_code' => 'surface', 'notes' => 'Scratch on the long side'];

        $this->actingAs($this->qc)->postJson(route('qc.inspections.store', $po), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.1.actual_width' => 'Line 2: Width is missing.',
                'attachments.0' => 'Line 1: Upload evidence photos for every NG item.',
            ])
            ->assertJsonMissingValidationErrors(['items.0.actual_length']);

        $create = route('qc.inspections.create', ['po_id' => $po, 'shipment_id' => $shipment]);
        $html = $this->from($create)->followingRedirects()->post(route('qc.inspections.store', $po), $payload)->assertOk()->getContent();
        $this->assertStringContainsString('value="299.5"', $this->inputTag($html, 'items[0][actual_length]'));
        $this->assertMatchesRegularExpression('/<input[^>]*name="items\[0\]\[status\]"[^>]*value="ng"[^>]*checked/', $html);
        $this->assertStringContainsString('Scratch on the long side</textarea>', $html);
        $this->assertSame(['surface', ''], $this->chosenDefects($html), 'the type is put back when the NG row is opened again');
        $this->assertSame(0, QcInspection::count());

        // A tampered list is not a type: the form still opens, with nothing chosen.
        $payload['items'][0]['defect_code'] = ['surface'];
        $html = $this->from($create)->followingRedirects()->post(route('qc.inspections.store', $po), $payload)->assertOk()->getContent();
        $this->assertSame(['', ''], $this->chosenDefects($html));
    }

    public function test_an_ng_line_asks_for_its_defect_type_before_the_photos(): void
    {
        [$po, $shipment] = $this->arrivedPurchaseOrder('PO/10/2026/315', $this->qcMaterials(2));

        foreach ([true, false] as $flush) {
            config(['ui.flush_layout.enabled' => $flush]);
            $html = $this->form($po, $shipment);

            // One list, cloned under a line that is marked NG.
            $this->assertSame(1, preg_match_all('/<select[^>]*\bname="items\[__INDEX__\]\[defect_code\]"[^>]*>(.*?)<\/select>/s', $html, $select));
            $this->assertMatchesRegularExpression('/\srequired\b/', $select[0][0]);
            preg_match_all('/<option value="([^"]*)"/', $select[1][0], $options);
            $this->assertSame(['', ...array_column(QcDefectType::cases(), 'value')], $options[1]);

            $this->assertMatchesRegularExpression('/<label[^>]*\bfor="defect-__INDEX__"[^>]*>.*?'.preg_quote(__('qc.entry.defect_type'), '/').'.*?__LINE__.*?<\/label>/s', $html, 'the name of the field says which line it belongs to');
            $this->assertLessThan(strpos($html, 'name="attachments[__INDEX__][]"'), strpos($html, 'name="items[__INDEX__][defect_code]"'));
        }
    }

    public function test_a_refused_photo_names_its_line_and_nothing_is_saved(): void
    {
        Storage::fake('private');
        [$po, $shipment, $prItems] = $this->arrivedPurchaseOrder('PO/10/2026/314', $this->qcMaterials(3));
        $payload = $this->inspectionPayload($shipment, $prItems);
        foreach ([0, 2] as $index) {
            $payload['items'][$index] = [...$payload['items'][$index], 'status' => 'ng', 'defect_code' => 'surface'];
        }
        $good = UploadedFile::fake()->image('good.jpg', 40, 40);
        $refused = fn (UploadedFile $file) => $this->actingAs($this->qc)->post(
            route('qc.inspections.store', $po),
            [...$payload, 'attachments' => [0 => [$good], 2 => [$file]]],
            ['Accept' => 'application/json'],
        )->assertStatus(422);

        $refused(UploadedFile::fake()->create('report.pdf', 4, 'application/pdf'))
            ->assertJsonValidationErrors(['attachments.2.0' => 'Line 3: NG evidence photos must be JPG, JPEG, or PNG files.']);

        // The type is right but the picture was cut short, which only the content check can see.
        $refused(UploadedFile::fake()->createWithContent('cut.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00"))
            ->assertJsonValidationErrors(['attachments.2' => 'Line 3: '.__('file_security.errors.image')]);

        $this->assertSame(0, QcInspection::count());
        $this->assertSame([], Storage::disk('private')->allFiles(), 'the good photo of the first line is cleaned up as well');
    }

    public function test_every_line_and_its_ng_photos_are_saved_with_one_submit(): void
    {
        Storage::fake('private');
        [$po, $shipment, $prItems] = $this->arrivedPurchaseOrder('PO/10/2026/312', $this->qcMaterials(50));
        $payload = $this->inspectionPayload($shipment, $prItems);
        $payload['items'][49] = [...$payload['items'][49], 'status' => 'ng', 'defect_code' => 'internal'];
        $payload['attachments'] = [49 => [UploadedFile::fake()->image('crack.jpg', 40, 40), UploadedFile::fake()->image('edge.png', 40, 40)]];

        $response = $this->actingAs($this->qc)->post(route('qc.inspections.store', $po), $payload, ['Accept' => 'application/json'])->assertOk();

        $inspection = QcInspection::sole();
        $response->assertExactJson(['redirect' => route('qc.inspections.show', $inspection)]);
        $this->assertSame('ng', $inspection->status);
        $this->assertSame(50, $inspection->items()->count());
        $this->assertSame(1, $inspection->items()->where('status', 'ng')->count());
        $this->assertSame(2, $inspection->attachments()->count());
    }

    public function test_the_form_is_the_same_table_when_the_flush_surface_is_off(): void
    {
        config(['ui.flush_layout.enabled' => false]);
        [$po, $shipment] = $this->arrivedPurchaseOrder('PO/10/2026/313', $this->qcMaterials(12));

        $html = $this->form($po, $shipment);

        $this->assertSame(1, preg_match_all('/<table[^>]*data-adasi-matrix/', $html));
        $this->assertSame(12, substr_count($html, 'data-qc-line '));
        $this->assertStringNotContainsString('ui-infor-form', $html);
        $this->assertSame(1, substr_count($html, 'id="btnSubmit"'));
        $this->assertSame(1, preg_match_all('/<h1\b/', $html));
    }

    private function form(PurchaseOrder $po, Shipment $shipment): string
    {
        return $this->actingAs($this->qc)->get(route('qc.inspections.create', ['po_id' => $po, 'shipment_id' => $shipment]))->assertOk()->getContent();
    }

    private function queriesFor(PurchaseOrder $po, Shipment $shipment): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->form($po, $shipment);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function inputTag(string $html, string $name): string
    {
        $this->assertSame(1, preg_match('/<input[^>]*name="'.preg_quote($name, '/').'"[^>]*>/s', $html, $match), $name);

        return $match[0];
    }

    /** @return array<string, mixed> */
    private function formConfig(string $html): array
    {
        $this->assertSame(1, preg_match('/<script type="application\/json" data-qc-inspection-config>(.*?)<\/script>/s', $html, $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> the defect type each line carries for its NG row, in form order */
    private function chosenDefects(string $html): array
    {
        preg_match_all('/<tbody[^>]*\bdata-defect="([^"]*)"/', $html, $defects);

        return $defects[1];
    }
}
