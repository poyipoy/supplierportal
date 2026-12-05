<?php

namespace App\Services\SupplierAudit;

use App\Enums\SupplierAuditStatus;
use App\Models\SupplierAudit;
use App\Models\SupplierAuditAnswer;
use App\Models\SupplierAuditStatusHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplierAuditAnswerService
{
    public function __construct(private readonly SupplierAuditNotifier $notifier) {}

    /**
     * Simpan draft atau submit jawaban supplier. Format input mengikuti template audit:
     * Ya/Tidak memakai `answer` + `score`; skala 0–4 / N/A memakai `rating` ('0'–'4' atau 'NA').
     *
     * @param  array<int|string, array{answer?: ?string, score?: mixed, rating?: mixed}>  $answers  keyed by supplier_audit_criterion_id
     */
    public function save(User $supplier, SupplierAudit $audit, array $answers, bool $submit): SupplierAudit
    {
        if (count($answers) > 150) {
            throw ValidationException::withMessages(['answers' => __('supplier_audit.errors.answer_limit', ['count' => 150])]);
        }
        [$locked, $history] = DB::transaction(function () use ($supplier, $audit, $answers, $submit) {
            $locked = SupplierAudit::whereKey($audit->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $locked->supplier_id !== (int) $supplier->id || ! $locked->isEditableBySupplier()) {
                throw ValidationException::withMessages(['answers' => __('supplier_audit.errors.locked')]);
            }

            $rows = $locked->answers()->get()->keyBy('supplier_audit_criterion_id');
            $scale = $locked->usesScale();

            foreach ($answers as $criterionId => $input) {
                /** @var SupplierAuditAnswer|null $row */
                $row = $rows->get((int) $criterionId);
                if ($row === null || ! is_array($input)) {
                    throw ValidationException::withMessages(['answers' => __('supplier_audit.errors.invalid_criterion')]);
                }

                [$answer, $score] = $scale ? $this->normalizeRating($input, $row) : $this->normalize($input, $row);
                if ($row->answer !== $answer || $row->score !== $score) {
                    $row->forceFill(['answer' => $answer, 'score' => $score])->save();
                }
            }

            if ($submit) {
                $this->assertComplete($rows, $scale);

                $locked = app(SupplierAuditStateEngine::class)->transition(
                    audit: $locked,
                    target: SupplierAuditStatus::SUBMITTED,
                    actor: $supplier,
                    metadata: ['history_event' => SupplierAuditStatusHistory::EVENT_SUBMITTED],
                    attributes: ['submitted_at' => now()],
                );
                /** @var SupplierAuditStatusHistory $history */
                $history = $locked->getRelation('latestTransitionHistory')
                    ?? $locked->statusHistories()->latest('id')->first();

                return [$locked, $history];
            }

            if ($locked->status === SupplierAudit::STATUS_ASSIGNED) {
                $locked = app(SupplierAuditStateEngine::class)->transition(
                    audit: $locked,
                    target: SupplierAuditStatus::DRAFT,
                    actor: $supplier,
                    metadata: ['history_event' => SupplierAuditStatusHistory::EVENT_DRAFT_STARTED],
                );
            }

            return [$locked, null];
        });

        if ($history !== null) {
            $this->notifier->submitted($locked, $history);
        }

        return $locked;
    }

    /**
     * D3: Tidak → score null (dipaksa); Ya → 1–5 atau null; belum dijawab → score null.
     *
     * @return array{0: ?string, 1: ?int}
     */
    private function normalize(array $input, SupplierAuditAnswer $row): array
    {
        if (array_key_exists('rating', $input)) {
            throw ValidationException::withMessages(['answers.'.$row->supplier_audit_criterion_id.'.rating' => __('supplier_audit.errors.answer_format')]);
        }

        $answer = array_key_exists('answer', $input) ? $input['answer'] : $row->answer;
        $answer = in_array($answer, SupplierAuditAnswer::ANSWERS, true) ? $answer : null;

        if ($answer !== SupplierAuditAnswer::ANSWER_YES) {
            return [$answer, null];
        }

        $score = array_key_exists('score', $input) ? $input['score'] : $row->score;
        if ($score === null || $score === '') {
            return [$answer, null];
        }

        $score = filter_var($score, FILTER_VALIDATE_INT);
        if ($score === false || $score < SupplierAuditAnswer::SCORE_MIN || $score > SupplierAuditAnswer::SCORE_MAX) {
            throw ValidationException::withMessages(['answers' => __('supplier_audit.errors.score_range')]);
        }

        return [$answer, $score];
    }

    /**
     * Skala: '0'–'4' → SCORED + skor; 'NA' → NA tanpa skor; kosong → belum diisi; key absen → tetap.
     * Hanya integer/string digit yang diterima (boolean dan desimal ditolak).
     *
     * @return array{0: ?string, 1: ?int}
     */
    private function normalizeRating(array $input, SupplierAuditAnswer $row): array
    {
        $key = 'answers.'.$row->supplier_audit_criterion_id.'.rating';
        if (array_key_exists('answer', $input) || array_key_exists('score', $input)) {
            throw ValidationException::withMessages([$key => __('supplier_audit.errors.answer_format')]);
        }
        if (! array_key_exists('rating', $input)) {
            return [$row->answer, $row->score];
        }

        $rating = $input['rating'];
        if ($rating === null || $rating === '') {
            return [null, null];
        }
        if ($rating === SupplierAuditAnswer::RATING_NA) {
            return [SupplierAuditAnswer::ANSWER_NA, null];
        }
        if (is_int($rating) || (is_string($rating) && ctype_digit($rating))) {
            $score = (int) $rating;
            if ($score >= SupplierAuditAnswer::SCALE_MIN && $score <= SupplierAuditAnswer::SCALE_MAX) {
                return [SupplierAuditAnswer::ANSWER_SCORED, $score];
            }
        }

        throw ValidationException::withMessages([$key => __('supplier_audit.errors.rating_range')]);
    }

    private function assertComplete($rows, bool $scale): void
    {
        $messages = [];
        foreach ($rows->sortBy('sort_order_snapshot') as $row) {
            $label = __('supplier_audit.fields.criterion_ref', [
                'section' => $row->section_code_snapshot,
                'number' => $row->criterion_number_snapshot,
            ]);

            if ($scale) {
                if (! $row->isComplete()) {
                    $messages['answers.'.$row->supplier_audit_criterion_id.'.rating'] = __('supplier_audit.errors.rating_required', ['criterion' => $label]);
                }
            } elseif ($row->answer === null) {
                $messages['answers.'.$row->supplier_audit_criterion_id.'.answer'] = __('supplier_audit.errors.answer_required', ['criterion' => $label]);
            } elseif ($row->answer === SupplierAuditAnswer::ANSWER_YES && $row->score === null) {
                $messages['answers.'.$row->supplier_audit_criterion_id.'.score'] = __('supplier_audit.errors.score_required', ['criterion' => $label]);
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }
}
