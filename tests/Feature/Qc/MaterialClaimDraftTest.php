<?php

namespace Tests\Feature\Qc;

use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\QcItem;
use App\Models\User;
use App\Support\Procurement\ClaimDraftBuilder;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\QcInspectionFixtures;
use Tests\TestCase;

/**
 * QC-04: the claim description is drafted from the QC measurements, and Purchasing and the supplier
 * read the same ordered-versus-actual table.
 */
class MaterialClaimDraftTest extends TestCase
{
    use QcInspectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQcUsers();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_draft_compares_every_ng_material_with_what_was_ordered_and_leaves_ok_rows_out(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/100');

        $this->assertSame(implode("\n", [
            'NG inspection result for PO PO/10/2026/100.',
            '',
            '1. SKD11-F (Flat)',
            '- Thickness: ordered 10 mm, actual 10.5 mm (+5%)',
            '- Width: ordered 100 mm, actual 100 mm (0%)',
            '- Length: ordered 200 mm, actual 199 mm (-0.5%)',
            '- Weight per unit: ordered 8 kg, actual 7.5 kg (-6.25%)',
            'QC note: Burr on one edge',
            '',
            '2. SKD11-R (Round)',
            '- Outer D.: ordered 50 mm, actual 52 mm (+4%)',
            '- Length: ordered 300 mm, actual 300 mm (0%)',
            '- Weight per unit: ordered 12.5 kg, actual 12.5 kg (0%)',
            '',
            '3. SCM440-H (Hollow)',
            '- Inner D.: ordered 40 mm, actual 41 mm (+2.5%)',
            '- Outer D.: ordered 80 mm, actual 79.5 mm (-0.63%)',
            '- Length: ordered 3000 mm, actual 3000 mm (0%)',
            '- Weight per unit: ordered 8 kg, actual 8 kg (0%)',
            'QC note: Bore is off centre',
        ]), ClaimDraftBuilder::draft($this->loaded($inspection)));
    }

    public function test_the_offered_size_is_the_one_compared_when_it_differs_from_the_request(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/101', [
            ['material_name' => 'S45C', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 8, 'offer' => ['available_thickness' => 12]],
            ['material_name' => 'SCM440', 'shape' => 'Hollow', 'd_outer' => 80, 'd_inner' => 40, 'length' => 3000, 'weight_needed' => 8, 'offer' => ['available_length_min' => 2900, 'available_length_max' => 3100]],
        ]);
        $inspection = $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'actual_thickness' => 11],
            1 => ['status' => 'ng', 'actual_length' => 3200],
        ]);

        $draft = ClaimDraftBuilder::draft($this->loaded($inspection));

        $this->assertStringContainsString('- Thickness: ordered 12 mm, actual 11 mm (-8.33%)', $draft);
        // An ordered length range is shown and never compared: no percentage is made up for it.
        $this->assertStringContainsString('- Length: ordered 2900 - 3100 mm, actual 3200 mm'."\n", $draft);
        $this->assertStringNotContainsString('tolerance', strtolower($draft));
    }

    public function test_the_offered_weight_is_the_one_compared_when_it_differs_from_the_request(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/125', [
            ['material_name' => 'S45C', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 8, 'offer' => ['available_thickness' => 12, 'offered_weight_per_unit' => 9.6]],
        ]);
        $inspection = $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'actual_thickness' => 12, 'actual_weight' => 9.6, 'notes' => 'Burr'],
        ]);

        $this->assertStringContainsString('- Weight per unit: ordered 9.6 kg, actual 9.6 kg (0%)', ClaimDraftBuilder::draft($this->loaded($inspection)));
        $weight = $this->loaded($inspection)->items->first()->measurements()['weight'];
        $this->assertSame(['9.6', '8', false], [$weight['ordered'], $weight['requested'], $weight['differs']]);
    }

    public function test_a_purchase_order_without_a_shipment_compares_with_the_request(): void
    {
        [$po, $lines] = $this->quotedPurchaseOrder('PO/10/2026/102', [
            ['material_name' => 'S45C', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 8, 'offer' => ['available_thickness' => 12]],
        ]);
        $inspection = $this->inspectionFor($po, null, collect([$lines[0][0]]), [0 => ['status' => 'ng', 'actual_thickness' => 11]]);

        // Without a shipment line only the request is known, so neither the draft nor the table calls it ordered.
        $this->assertStringContainsString('- Thickness: requested 10 mm, actual 11 mm (+10%)', ClaimDraftBuilder::draft($this->loaded($inspection)));
        $createResponse = $this->createPage($inspection)->assertOk()->assertSee(__('qc.copy.requested_value', ['value' => '10']));
        $submitButton = $this->xpath($createResponse)->query('//form[@id="claimForm"]//button[@type="submit"]')->item(0);
        $this->assertNotNull($submitButton);
        $submitClass = (string) $submitButton->attributes->getNamedItem('class')?->nodeValue;
        $this->assertStringContainsString('tw:bg-button-primary', $submitClass);
        $this->assertStringNotContainsString('tw:bg-error', $submitClass);
    }

    public function test_missing_measurements_and_missing_records_never_become_invented_values(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/103', [
            ['material_name' => 'S45C', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 8],
            ['material_name' => 'SKD11', 'shape' => 'Round', 'd_outer' => 50, 'length' => 300, 'weight_needed' => 12.5],
        ]);
        $inspection = $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'actual_thickness' => null, 'actual_width' => 101, 'actual_length' => null, 'actual_weight' => null, 'notes' => null],
            1 => ['status' => 'ng', 'actual_d_outer' => null, 'actual_length' => null, 'actual_weight' => null, 'notes' => '  '],
        ]);

        $draft = ClaimDraftBuilder::draft($this->loaded($inspection));
        $this->assertStringContainsString("1. S45C (Flat)\n- Width: ordered 100 mm, actual 101 mm (+1%)\n\n2. SKD11 (Round)\n", $draft);
        $this->assertStringEndsWith('No measurement was recorded for this material.', $draft);
        $this->assertStringNotContainsString('QC note', $draft);
        $this->assertStringNotContainsString('Thickness', $draft);

        $orphan = $this->loaded($inspection);
        $orphan->setRelation('purchaseOrder', null);
        $first = $orphan->items->first();
        $first->setRelation('prItem', null);
        $first->setRelation('shipmentItem', null);
        $orphan->setRelation('items', new EloquentCollection([$first]));

        $this->assertSame(implode("\n", [
            'NG inspection result.',
            '',
            '1. Material not recorded',
            '- Width: ordered value not recorded, actual 101 mm',
        ]), ClaimDraftBuilder::draft($orphan));
    }

    public function test_an_inspection_without_ng_rows_drafts_nothing(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/104', $this->qcMaterials(2));
        $inspection = $this->inspectionFor($po, $shipment, $items);

        $this->assertSame('', ClaimDraftBuilder::draft($this->loaded($inspection)));
        $this->assertSame([], ClaimDraftBuilder::materials($this->loaded($inspection)));
    }

    public function test_the_draft_is_the_first_value_of_the_description_and_the_resolution_stays_empty(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/105');

        $response = $this->createPage($inspection)->assertOk();

        $this->assertSame(ClaimDraftBuilder::draft($this->loaded($inspection)), $this->textarea($response, 'description'));
        $this->assertSame('', $this->textarea($response, 'resolution_expected'));
        $response->assertSee(__('claims.comparison.draft_help'));
    }

    public function test_what_purchasing_typed_wins_over_the_draft_even_when_they_emptied_it(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/106');
        $form = route('purchasing.claims.create', $inspection);
        $post = fn (mixed $description): TestResponse => $this->actingAs($this->purchasing)
            ->from($form)
            ->followingRedirects()
            ->post(route('purchasing.claims.store'), [
                'inspection_id' => $inspection->id,
                'description' => $description,
                'resolution_expected' => '',
                'deadline' => now()->addWeek()->toDateString(),
            ]);

        $this->assertSame('Edited by Purchasing', $this->textarea($post('Edited by Purchasing')->assertOk(), 'description'));
        $this->assertSame('', $this->textarea($post('')->assertOk(), 'description'));
        // A tampered list is not a text: the page still renders, with the draft.
        $this->assertStringStartsWith('NG inspection result', $this->textarea($post(['x'])->assertOk(), 'description'));
        $this->assertSame(0, MaterialClaim::count());
    }

    public function test_the_draft_stays_english_for_a_reader_who_uses_indonesian(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/107');
        $this->purchasing->preference()->create([...config('user_preferences.defaults'), 'locale' => 'id', 'number_format' => 'indonesian']);

        $response = $this->createPage($inspection)->assertOk();

        $this->assertSame('id', app()->getLocale());
        $draft = $this->textarea($response, 'description');
        $this->assertStringContainsString("- Outer D.: ordered 50 mm, actual 52 mm (+4%)\n", $draft);
        $this->assertStringContainsString('actual 10.5 mm', $draft);
        $response->assertSee(__('claims.comparison.draft_help', [], 'id'));
        // The table follows the reader's number format and language; the text sent to the supplier does not.
        $this->assertStringContainsString('10,5', $this->comparisonText($response));
        $this->assertStringContainsString(__('claims.comparison.ordered', [], 'id'), $this->comparisonText($response));
    }

    public function test_purchasing_and_the_supplier_read_the_same_table(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/108');
        $claim = $this->claimFor($inspection);

        $pages = [
            'create' => null,
            'purchasing' => $this->actingAs($this->purchasing)->get(route('purchasing.claims.show', $claim))->assertOk(),
            'supplier' => $this->actingAs($this->supplier)->get(route('supplier.claims.show', $claim))->assertOk(),
        ];
        $claim->forceDelete();
        $pages['create'] = $this->createPage($inspection)->assertOk();

        $tables = array_map($this->comparisonText(...), $pages);
        $this->assertSame($tables['create'], $tables['purchasing']);
        $this->assertSame($tables['create'], $tables['supplier']);
        foreach (['SKD11-F', 'SKD11-R', 'SCM440-H', 'Burr on one edge', 'Bore is off centre', '10.5', '+5%', '-6.25%'] as $expected) {
            $this->assertStringContainsString($expected, $tables['supplier']);
        }
        // Over the limit is said in words, not only with a colour.
        $this->assertStringContainsString(__('qc.record.difference_over_option', ['percent' => QcItem::DIFFERENCE_LIMIT_PERCENT]), $tables['supplier']);
        $this->assertStringNotContainsString('SKD11-OK', $tables['supplier']);
        // Nothing about money or people reaches the supplier through the table.
        foreach (['USD', 'price', $this->qc->name, $this->purchasing->name] as $hidden) {
            $this->assertStringNotContainsStringIgnoringCase($hidden, $tables['supplier']);
        }
    }

    public function test_the_table_keeps_a_dimension_that_was_not_measured_and_the_requested_size(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/109', [
            ['material_name' => 'S45C', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 8, 'offer' => ['available_thickness' => 12]],
        ]);
        $inspection = $this->inspectionFor($po, $shipment, $items, [0 => ['status' => 'ng', 'actual_thickness' => 12, 'actual_length' => null]]);

        $table = $this->comparisonText($this->createPage($inspection)->assertOk());

        $this->assertStringContainsString(__('qc.copy.requested_value', ['value' => '10']), $table);
        $this->assertStringContainsString(__('claims.comparison.not_measured'), $table);
    }

    public function test_a_qc_note_with_markup_is_text_on_every_page(): void
    {
        $note = '<img src=x onerror=alert(1)> "quoted" \'single\' </textarea><script>alert(2)</script>';
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/110', $this->qcMaterials(1));
        $inspection = $this->inspectionFor($po, $shipment, $items, [0 => ['status' => 'ng', 'notes' => $note]]);

        $create = $this->createPage($inspection)->assertOk();
        $this->assertStringContainsString($note, $this->textarea($create, 'description'));
        $claim = $this->claimFor($inspection, ['description' => ClaimDraftBuilder::draft($this->loaded($inspection))]);

        foreach ([
            $create,
            $this->actingAs($this->purchasing)->get(route('purchasing.claims.show', $claim)),
            $this->actingAs($this->supplier)->get(route('supplier.claims.show', $claim)),
        ] as $response) {
            $response->assertOk()->assertDontSee('<img src=x', false)->assertDontSee('<script>alert(2)', false);
            $this->assertStringContainsString($note, $this->comparisonText($response));
        }
    }

    public function test_sixty_ng_materials_stay_bounded_in_length_and_queries(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/111', $this->qcMaterials(1));
        $one = $this->inspectionFor($po, $shipment, $items, [0 => ['status' => 'ng', 'notes' => 'Crack']]);
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/112', $this->qcMaterials(60));
        $sixty = $this->inspectionFor($po, $shipment, $items, array_fill(0, 60, ['status' => 'ng', 'notes' => 'Crack']));

        $draft = ClaimDraftBuilder::draft($this->loaded($sixty));
        $this->assertSame(60, preg_match_all('/^\d+\. /m', $draft));
        $this->assertSame(60, substr_count($draft, 'QC note: Crack'));

        $oneClaim = $this->claimFor($one);
        $sixtyClaim = $this->claimFor($sixty);
        $pages = fn (MaterialClaim $claim): array => [
            'purchasing' => [$this->purchasing, route('purchasing.claims.show', $claim)],
            'supplier' => [$this->supplier, route('supplier.claims.show', $claim)],
        ];
        foreach (['purchasing', 'supplier'] as $role) {
            [$user, $url] = $pages($oneClaim)[$role];
            $this->queries($user, $url);
            $this->assertSame($this->queries($user, $url), $this->queries($user, $pages($sixtyClaim)[$role][1]), "$role claim page");
        }

        $oneClaim->forceDelete();
        $sixtyClaim->forceDelete();
        $this->queries($this->purchasing, route('purchasing.claims.create', $one));
        $this->assertSame(
            $this->queries($this->purchasing, route('purchasing.claims.create', $one)),
            $this->queries($this->purchasing, route('purchasing.claims.create', $sixty)),
            'create page',
        );
    }

    public function test_long_notes_are_pointed_to_and_never_cut_and_the_draft_can_be_stored(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/113', $this->qcMaterials(60));
        $results = array_fill(0, 60, ['status' => 'ng', 'notes' => str_repeat('Porosity seen. ', 200)]);
        $results[4]['notes'] = 'Short note stays';
        $inspection = $this->inspectionFor($po, $shipment, $items, $results);

        $draft = ClaimDraftBuilder::draft($this->loaded($inspection));
        $submitted = str_replace("\n", "\r\n", $draft);

        $this->assertLessThanOrEqual(ClaimDraftBuilder::MAX_BYTES, strlen($submitted));
        $this->assertSame(60, preg_match_all('/^\d+\. /m', $draft));
        $this->assertSame(59, substr_count($draft, 'QC note: too long to repeat here. Read it in the NG material table of this claim.'));
        $this->assertStringContainsString('QC note: Short note stays', $draft);
        $this->assertStringNotContainsString('Porosity seen.', $draft);

        $this->store($inspection, ['description' => $submitted])->assertSessionHasNoErrors();
        $this->assertSame($submitted, MaterialClaim::sole()->description);
    }

    public function test_a_list_too_long_for_the_description_says_how_many_materials_it_left_out(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/114', $this->qcMaterials(1));
        $inspection = $this->loaded($this->inspectionFor($po, $shipment, $items, [0 => ['status' => 'ng', 'notes' => 'Crack']]));
        $row = $inspection->items->first();
        $inspection->setRelation('items', new EloquentCollection(array_map(fn () => $row, range(1, 900))));

        $draft = ClaimDraftBuilder::draft($inspection);

        $this->assertLessThanOrEqual(ClaimDraftBuilder::MAX_BYTES, strlen(str_replace("\n", "\r\n", $draft)));
        $this->assertSame(1, preg_match('/(\d+) more NG materials are not listed here\. Read the full list in the NG material table of this claim\.$/', $draft, $match));
        $this->assertSame(900, preg_match_all('/^\d+\. /m', $draft) + (int) $match[1]);
    }

    public function test_a_description_too_large_to_store_is_a_field_error(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/115');

        $this->store($inspection, ['description' => str_repeat('é', 33000)])
            ->assertSessionHasErrors(['description' => __('claims.validation.text_too_long')]);
        $this->store($inspection, ['resolution_expected' => str_repeat('é', 33000)])
            ->assertSessionHasErrors(['resolution_expected' => __('claims.validation.text_too_long')]);
        $this->assertSame(0, MaterialClaim::count());

        $claim = $this->claimFor($inspection);
        $this->actingAs($this->supplier)->post(route('supplier.claims.respond', $claim), ['supplier_response' => str_repeat('é', 33000)])
            ->assertSessionHasErrors(['supplier_response' => __('claims.validation.text_too_long')]);
        $this->assertNull($claim->fresh()->supplier_response);
    }

    public function test_malformed_input_is_a_field_error_and_never_a_server_error(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/126');

        $this->store($inspection, ['inspection_id' => [$inspection->id]])->assertSessionHasErrors('inspection_id');
        $this->store($inspection, ['deadline' => now()->addWeek()->toDateString().' 23:00'])->assertSessionHasErrors('deadline');
        $this->assertSame(0, MaterialClaim::count());

        $url = route('purchasing.claims.create', $inspection).'?return_url[]=x';
        $this->actingAs($this->purchasing)->get($url)->assertOk();
        $this->store($inspection, ['return_url' => ['x']])->assertRedirect(route('purchasing.claims.show', MaterialClaim::sole()));
    }

    public function test_the_inspection_date_is_the_jakarta_day(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/127');
        // 18:00 UTC on 12 October is already 01:00 on 13 October in Jakarta.
        $inspection->forceFill(['inspected_at' => '2026-10-12 18:00:00'])->save();

        $this->createPage($inspection)->assertOk()->assertSee('13 Oct 2026, 01:00 WIB')->assertDontSee('12 Oct 2026');
    }

    public function test_storing_sends_the_same_claim_and_notification_as_before(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/116');
        $this->createPage($inspection)->assertOk();
        $this->assertSame(0, MaterialClaim::count(), 'opening the form sends nothing');
        $this->assertSame(0, $this->supplier->notifications()->count());

        $this->store($inspection, ['description' => 'Purchasing text', 'resolution_expected' => 'Replace'])->assertSessionHasNoErrors();

        $claim = MaterialClaim::sole();
        $this->assertSame(['Purchasing text', 'Replace', 'pending', $this->supplier->id], [$claim->description, $claim->resolution_expected, $claim->status, $claim->supplier_id]);
        $notification = $this->supplier->notifications()->sole();
        $this->assertStringContainsString('claims', (string) json_encode($notification->data));
        $this->assertStringNotContainsString('Purchasing text', (string) json_encode($notification->data));
    }

    public function test_only_purchasing_opens_the_form_and_only_the_owner_reads_the_claim(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/117');

        foreach (['supplier', 'qc', 'finance', 'ga', 'admin'] as $role) {
            $user = $role === 'supplier' ? $this->supplier : User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get(route('purchasing.claims.create', $inspection))->assertForbidden();
        }

        $claim = $this->claimFor($inspection);
        $other = User::factory()->create(['role' => 'supplier']);
        $this->actingAs($other)->get(route('supplier.claims.show', $claim))->assertForbidden();

        $localOnly = User::factory()->create(['role' => 'supplier']);
        DB::table('supplier_scopes')->where('supplier_id', $localOnly->id)->delete();
        DB::table('supplier_scopes')->insert(['supplier_id' => $localOnly->id, 'scope' => 'local', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($localOnly)->get(route('supplier.claims.show', $claim))->assertForbidden();
    }

    public function test_an_ok_or_already_claimed_inspection_still_redirects(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/118', $this->qcMaterials(1));
        $ok = $this->inspectionFor($po, $shipment, $items);
        $this->createPage($ok)->assertRedirect()->assertSessionHas('error', __('claims.copy.this_inspection_is_not_ng_and_does_not_require_a_claim'));

        $claimed = $this->threeShapeInspection('PO/10/2026/119');
        $this->claimFor($claimed)->delete();
        $this->createPage($claimed)->assertRedirect()->assertSessionHas('error', __('claims.copy.a_claim_has_already_been_created_for_this_inspection'));
    }

    public function test_a_deleted_purchase_order_or_inspection_does_not_break_the_pages(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/120');
        $claim = $this->claimFor($inspection);
        $inspection->delete();

        $this->actingAs($this->purchasing)->get(route('purchasing.claims.show', $claim))->assertOk()->assertSee(__('claims.record.no_ng_items'));
        $this->actingAs($this->supplier)->get(route('supplier.claims.show', $claim))->assertOk()->assertSee(__('claims.record.no_ng_items'));

        $orphan = $this->threeShapeInspection('PO/10/2026/121');
        PurchaseOrder::findOrFail($orphan->po_id)->delete();
        $this->createPage($orphan)->assertRedirect()->assertSessionHas('error', __('claims.copy.inspection_po_was_not_found'));
    }

    public function test_the_response_deadline_starts_tomorrow_in_jakarta(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/122');
        // 18:00 UTC on 23 December is already 01:00 on 24 December in Jakarta.
        Carbon::setTestNow(Carbon::parse('2026-12-23 18:00:00', 'UTC'));

        $this->createPage($inspection)->assertOk()->assertSee('min="2026-12-25"', false);

        $this->store($inspection, ['deadline' => '2026-12-24'])
            ->assertSessionHasErrors(['deadline' => __('claims.validation.deadline_after_today', ['date' => '24 Dec 2026'])]);
        $this->assertSame(0, MaterialClaim::count());

        $this->store($inspection, ['deadline' => '2026-12-25'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-25', MaterialClaim::sole()->deadline->toDateString());
    }

    public function test_the_deadline_message_is_indonesian_for_an_indonesian_reader(): void
    {
        $inspection = $this->threeShapeInspection('PO/10/2026/123');
        $this->purchasing->preference()->create([...config('user_preferences.defaults'), 'locale' => 'id']);
        Carbon::setTestNow(Carbon::parse('2026-12-23 18:00:00', 'UTC'));

        $this->store($inspection, ['deadline' => '2026-12-24'])->assertSessionHasErrors('deadline');

        $message = session('errors')->first('deadline');
        $this->assertStringStartsWith('Pilih batas waktu tanggapan setelah', $message);
    }

    private function threeShapeInspection(string $poNumber): QcInspection
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder($poNumber, [
            ['material_name' => 'SKD11-F', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 8],
            ['material_name' => 'SKD11-OK', 'shape' => 'Flat', 'thickness' => 20, 'width' => 100, 'length' => 200, 'weight_needed' => 9],
            ['material_name' => 'SKD11-R', 'shape' => 'Round', 'd_outer' => 50, 'length' => 300, 'weight_needed' => 12.5],
            ['material_name' => 'SCM440-H', 'shape' => 'Hollow', 'd_outer' => 80, 'd_inner' => 40, 'length' => 3000, 'weight_needed' => 8],
        ]);

        return $this->inspectionFor($po, $shipment, $items, [
            0 => ['status' => 'ng', 'actual_thickness' => 10.5, 'actual_length' => 199, 'actual_weight' => 7.5, 'notes' => 'Burr on one edge'],
            2 => ['status' => 'ng', 'actual_d_outer' => 52],
            3 => ['status' => 'ng', 'actual_d_inner' => 41, 'actual_d_outer' => 79.5, 'notes' => 'Bore is off centre'],
        ]);
    }

    private function loaded(QcInspection $inspection): QcInspection
    {
        return QcInspection::with(['purchaseOrder', ...ClaimDraftBuilder::relations()])->findOrFail($inspection->id);
    }

    /** @param  array<string, mixed>  $attributes */
    private function claimFor(QcInspection $inspection, array $attributes = []): MaterialClaim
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
            ...$attributes,
        ]);
    }

    private function createPage(QcInspection $inspection): TestResponse
    {
        return $this->actingAs($this->purchasing)->get(route('purchasing.claims.create', $inspection));
    }

    /** @param  array<string, mixed>  $data */
    private function store(QcInspection $inspection, array $data = []): TestResponse
    {
        return $this->actingAs($this->purchasing)->post(route('purchasing.claims.store'), [
            'inspection_id' => $inspection->id,
            'description' => 'NG claim',
            'resolution_expected' => 'Replace',
            'deadline' => now()->addWeek()->toDateString(),
            ...$data,
        ]);
    }

    private function queries(User $user, string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user)->get($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$response->getContent());

        return new DOMXPath($document);
    }

    private function textarea(TestResponse $response, string $name): string
    {
        // Read the source, not the DOM: an HTML parser used in tests does not treat textarea content as raw text.
        $this->assertSame(1, preg_match('/<textarea[^>]*name="'.$name.'"[^>]*>(.*?)<\/textarea>/s', $response->getContent(), $match), "textarea $name");

        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
    }

    private function comparisonText(TestResponse $response): string
    {
        $tables = $this->xpath($response)->query('//table[@data-claim-comparison]');
        $this->assertSame(1, $tables->length, 'one comparison table');

        return trim((string) preg_replace('/\s+/u', ' ', $tables->item(0)->textContent));
    }
}
