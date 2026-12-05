<?php

namespace Tests\Feature\SupplierAudit;

use App\Models\SupplierAudit;
use App\Models\SupplierAuditAnswer;
use App\Models\SupplierAuditStatusHistory;
use App\Models\SupplierAuditTemplate;
use App\Services\SupplierAudit\SupplierAuditAnswerService;
use App\Services\VendorMaster\SupplierScorecardService;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Checklist Audit Subcont (template v2): Skor 0–4 atau N/A per kriteria; N/A dikeluarkan dari skor maksimum.
 */
class SupplierAuditScaleAnswerTest extends SupplierAuditTestCase
{
    public function test_new_assignment_snapshots_the_subcont_checklist(): void
    {
        $audit = $this->assign($this->supplier());

        $this->assertTrue($audit->usesScale());
        $rows = $audit->answers()->get();
        $this->assertCount(26, $rows);
        $this->assertSame('1', $rows->first()->section_code_snapshot);
        $this->assertSame('PROCESS QUALITY CONTROL', $rows->first()->section_title_snapshot);
        $this->assertSame(1, $rows->first()->criterion_number_snapshot);
        $this->assertSame('Setiap perubahan 4M (Man, Machine, Method, Material) dikendalikan, dan customer diberi tahu sebelum perubahan diterapkan.', $rows->first()->criterion_text_snapshot);
        $this->assertSame(['9', 3], [$rows->last()->section_code_snapshot, $rows->last()->criterion_number_snapshot]);
        $this->assertTrue($rows->every(fn (SupplierAuditAnswer $row) => $row->answer === null && $row->score === null));
    }

    public function test_edit_page_renders_one_scale_radiogroup_per_criterion(): void
    {
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);

        $response = $this->actingAs($supplier)->get(route('local-supplier.supplier-audits.edit', $audit))->assertOk();
        $html = $response->getContent();

        $this->assertSame(9, substr_count($html, 'data-section-code="'));
        $this->assertSame(26, substr_count($html, 'data-criterion-row="'));
        $this->assertSame(26, substr_count($html, 'data-rating-group'));
        $this->assertSame(26, substr_count($html, 'ui-audit-controls--scale'), 'Scale rows opt out of the v1 2-column score grid.');
        $this->assertSame(26 * 7, substr_count($html, '][rating]"'), 'One hidden field and six radios (0–4, N/A) per criterion.');
        $this->assertStringNotContainsString('][answer]"', $html);
        $this->assertStringNotContainsString('][score]"', $html);
        $this->assertDoesNotMatchRegularExpression('/<li\b[^>]*aria-labelledby=/', $html, 'listitem must not carry prohibited aria-labelledby.');
        $this->assertDoesNotMatchRegularExpression('/id="crit-\d+-error"[^>]*role="alert"/', $html, 'Per-row errors rely on aria-describedby, not simultaneous role=alert.');
        $response->assertSee($audit->template->title)
            ->assertSee(__('supplier_audit.scale.title'))
            ->assertSee(__('supplier_audit.scale.0'))
            ->assertSee(__('supplier_audit.scale.na'))
            ->assertSee(__('supplier_audit.form.shortcuts_scale'))
            ->assertSee('INSPECTION TOOLS, MC &amp; EQUIPMENT CONTROL', false);
    }

    public function test_draft_maps_ratings_keeps_absent_keys_and_clears_blank(): void
    {
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $cid = $this->firstCriterionId($audit);
        $url = route('local-supplier.supplier-audits.update', $audit);

        $this->actingAs($supplier)->putJson($url, ['action' => 'draft', 'answers' => [$cid => ['rating' => '3']]])->assertOk();
        $this->assertSame([SupplierAuditAnswer::ANSWER_SCORED, 3], $this->stored($audit, $cid));
        $this->assertSame(SupplierAudit::STATUS_DRAFT, $audit->fresh()->status);

        // Skor 0 adalah jawaban lengkap, termasuk bila dikirim sebagai integer JSON.
        $this->actingAs($supplier)->putJson($url, ['action' => 'draft', 'answers' => [$cid => ['rating' => 0]]])->assertOk();
        $this->assertSame([SupplierAuditAnswer::ANSWER_SCORED, 0], $this->stored($audit, $cid));
        $this->assertTrue($this->answerFor($audit, $cid)->isComplete());

        $this->actingAs($supplier)->putJson($url, ['action' => 'draft', 'answers' => [$cid => ['rating' => 'NA']]])->assertOk();
        $this->assertSame([SupplierAuditAnswer::ANSWER_NA, null], $this->stored($audit, $cid));

        $this->actingAs($supplier)->putJson($url, ['action' => 'draft', 'answers' => [$cid => []]])->assertOk();
        $this->assertSame([SupplierAuditAnswer::ANSWER_NA, null], $this->stored($audit, $cid), 'Absent key keeps the saved answer.');

        $this->actingAs($supplier)->putJson($url, ['action' => 'draft', 'answers' => [$cid => ['rating' => '']]])->assertOk();
        $this->assertSame([null, null], $this->stored($audit, $cid));
        $this->assertSame(1, $audit->statusHistories()->where('event', SupplierAuditStatusHistory::EVENT_DRAFT_STARTED)->count());
    }

    public static function invalidRatings(): array
    {
        return [
            'above scale' => ['5'],
            'negative' => ['-1'],
            'decimal' => ['1.5'],
            'lowercase na' => ['na'],
            'yes/no answer' => ['YES'],
            'boolean' => [true],
            'array' => [['3']],
        ];
    }

    #[DataProvider('invalidRatings')]
    public function test_invalid_ratings_are_rejected_without_changing_saved_answers(mixed $rating): void
    {
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $cid = $this->firstCriterionId($audit);
        app(SupplierAuditAnswerService::class)->save($supplier, $audit, [$cid => ['rating' => '2']], false);

        $this->actingAs($supplier)->patchJson(route('local-supplier.supplier-audits.autosave', $audit), [
            'action' => 'draft',
            'answers' => [$cid => ['rating' => $rating]],
        ])->assertUnprocessable()->assertJsonValidationErrors("answers.$cid.rating");

        $this->assertSame([SupplierAuditAnswer::ANSWER_SCORED, 2], $this->stored($audit, $cid));
    }

    public function test_yes_no_payload_is_rejected_for_a_scale_audit(): void
    {
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $cid = $this->firstCriterionId($audit);

        $this->actingAs($supplier)->putJson(route('local-supplier.supplier-audits.update', $audit), [
            'action' => 'draft',
            'answers' => [$cid => ['answer' => 'YES', 'score' => 3]],
        ])->assertUnprocessable()->assertJsonValidationErrors(["answers.$cid.answer", "answers.$cid.score"]);

        $this->assertSame([null, null], $this->stored($audit, $cid));
        $this->assertSame(SupplierAudit::STATUS_ASSIGNED, $audit->fresh()->status);
    }

    public function test_service_rejects_cross_format_input_even_without_the_form_request(): void
    {
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $cid = $this->firstCriterionId($audit);

        try {
            app(SupplierAuditAnswerService::class)->save($supplier, $audit, [$cid => ['answer' => 'NO']], false);
            $this->fail('Yes/No input must not be stored on a scale audit.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey("answers.$cid.rating", $exception->errors());
        }
        $this->assertSame([null, null], $this->stored($audit, $cid));
    }

    public function test_submit_requires_every_criterion_and_accepts_zero_and_na(): void
    {
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $url = route('local-supplier.supplier-audits.update', $audit);
        $answers = $this->completeRatings($audit);
        $ids = array_keys($answers);
        $answers[$ids[0]] = ['rating' => ''];

        $this->actingAs($supplier)->putJson($url, ['action' => 'submit', 'answers' => $answers])
            ->assertUnprocessable()->assertJsonValidationErrors("answers.{$ids[0]}.rating");
        $this->assertNotSame(SupplierAudit::STATUS_SUBMITTED, $audit->fresh()->status);

        $answers[$ids[0]] = ['rating' => '0'];
        $answers[$ids[1]] = ['rating' => 'NA'];
        $this->actingAs($supplier)->putJson($url, ['action' => 'submit', 'answers' => $answers])
            ->assertOk()->assertJson(['redirect' => route('local-supplier.supplier-audits.show', $audit)]);

        $audit = $audit->fresh();
        $this->assertSame(SupplierAudit::STATUS_SUBMITTED, $audit->status);
        $this->assertSame(['filled' => 26, 'total' => 26], $audit->progress());
        $listed = SupplierAudit::query()->withAnswerProgress()->findOrFail($audit->id);
        $this->assertSame([26, 26], [(int) $listed->completed_answers_count, (int) $listed->total_answers_count]);
    }

    public function test_section_and_audit_totals_follow_the_excel_formula(): void
    {
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $answers = $this->completeRatings($audit, '3');
        $ids = array_keys($answers);
        // Bagian 1: 4, 2, N/A → Skor 6, Maks. 8, Pencapaian 75%.
        $answers[$ids[0]] = ['rating' => '4'];
        $answers[$ids[1]] = ['rating' => '2'];
        $answers[$ids[2]] = ['rating' => 'NA'];
        app(SupplierAuditAnswerService::class)->save($supplier, $audit, $answers, true);
        $audit = $audit->fresh(['template', 'answers']);

        $first = $audit->answerSections()->first();
        $this->assertSame(['scored' => 2, 'na' => 1, 'empty' => 0, 'total' => 6, 'max' => 8, 'achievement' => 75], $first['scale']);

        // Seluruh audit: 6 + 23 × 3 = 75 dari 4 × 25 = 100.
        $this->assertSame(['scored' => 25, 'na' => 1, 'empty' => 0, 'total' => 75, 'max' => 100, 'achievement' => 75], SupplierAuditAnswer::scaleTotals($audit->answers));

        // Belum ada skor → Pencapaian kosong (Excel menampilkan sel kosong), bukan 0%.
        $this->assertNull(SupplierAuditAnswer::scaleTotals($this->assign($this->supplier())->answers)['achievement']);

        $scorecard = app(SupplierScorecardService::class)->forSupplier($supplier->fresh());
        $this->assertSame('75.00', $scorecard->metrics['audit_score']['percentage']);
    }

    public function test_review_pages_show_scale_results_for_purchasing_and_supplier(): void
    {
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $answers = $this->completeRatings($audit, '3');
        $ids = array_keys($answers);
        $answers[$ids[0]] = ['rating' => '4'];
        $answers[$ids[1]] = ['rating' => '1'];
        $answers[$ids[2]] = ['rating' => 'NA'];
        app(SupplierAuditAnswerService::class)->save($supplier, $audit, $answers, true);

        $section = __('supplier_audit.labels.section_scale', ['total' => 5, 'max' => 8, 'percent' => '63%']);
        $summary = __('supplier_audit.labels.scale_summary', ['total' => 74, 'max' => 100, 'percent' => '74%']);

        $this->actingAs($this->purchasing)->get(route('purchasing.supplier-audits.show', $audit))
            ->assertOk()
            ->assertSee($section)
            ->assertSee($summary)
            ->assertSee(__('supplier_audit.labels.summary_help_scale'))
            ->assertSee('data-answer-filter="na"', false)
            ->assertSee('<caption class="tw:sr-only">1. PROCESS QUALITY CONTROL</caption>', false)
            ->assertSee(__('supplier_audit.answer_filters.low_scale'))
            ->assertDontSee('data-answer-filter="no"', false);

        $this->actingAs($supplier)->get(route('local-supplier.supplier-audits.show', $audit))
            ->assertOk()
            ->assertSee('Checklist Audit Subcont')
            ->assertSee($section);
    }

    public function test_in_flight_v1_audit_keeps_yes_no_format_after_subcont_activation(): void
    {
        $this->useLegacyTemplate();
        $legacySupplier = $this->supplier();
        $legacy = $this->assign($legacySupplier);

        // Checklist Audit Subcont diaktifkan kembali (seperti setelah migrasi 2026_12_05_000002).
        SupplierAuditTemplate::query()->update(['is_active' => false]);
        SupplierAuditTemplate::where('version', 2)->update(['is_active' => true]);
        $scaleSupplier = $this->supplier();
        $scale = $this->assign($scaleSupplier);

        $this->assertFalse($legacy->fresh()->usesScale());
        $this->assertSame(121, $legacy->answers()->count());
        $this->assertTrue($scale->usesScale());

        $legacyCid = $this->firstCriterionId($legacy);
        $this->actingAs($legacySupplier)->putJson(route('local-supplier.supplier-audits.update', $legacy), [
            'action' => 'draft',
            'answers' => [$legacyCid => ['rating' => '3']],
        ])->assertUnprocessable()->assertJsonValidationErrors("answers.$legacyCid.rating");
        $this->actingAs($legacySupplier)->putJson(route('local-supplier.supplier-audits.update', $legacy), [
            'action' => 'draft',
            'answers' => [$legacyCid => ['answer' => 'YES', 'score' => 5]],
        ])->assertOk();
        $this->assertSame(['YES', 5], $this->stored($legacy, $legacyCid));

        $legacyHtml = $this->actingAs($legacySupplier)->get(route('local-supplier.supplier-audits.edit', $legacy))->assertOk()->getContent();
        $this->assertStringContainsString('][answer]"', $legacyHtml);
        $this->assertStringNotContainsString('][rating]"', $legacyHtml);

        $this->submitComplete($legacy->fresh(), $legacySupplier);
        $this->actingAs($this->purchasing)->get(route('purchasing.supplier-audits.show', $legacy))
            ->assertOk()
            ->assertSee('data-answer-filter="no"', false)
            ->assertDontSee('data-section-scale', false);
    }

    /** @return array{0: ?string, 1: ?int} */
    private function stored(SupplierAudit $audit, int $criterionId): array
    {
        $row = $this->answerFor($audit, $criterionId);

        return [$row->answer, $row->score];
    }
}
