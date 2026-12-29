<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $answer enum widened by raw SQL migrations
 */
class SupplierAuditAnswer extends Model
{
    // ─── Template Ya/Tidak (v1) ───

    public const ANSWER_YES = 'YES';

    public const ANSWER_NO = 'NO';

    /** Jawaban yang sah untuk template Ya/Tidak. */
    public const ANSWERS = [self::ANSWER_YES, self::ANSWER_NO];

    public const SCORE_MIN = 1;

    public const SCORE_MAX = 5;

    // ─── Template skala 0–4 / N/A (v2) ───

    /** Kriteria diberi skor; `score` wajib 0–4 (CHECK constraint). */
    public const ANSWER_SCORED = 'SCORED';

    /** Tidak relevan; `score` kosong dan dikeluarkan dari skor maksimum. */
    public const ANSWER_NA = 'NA';

    public const SCALE_MIN = 0;

    public const SCALE_MAX = 4;

    /** Nilai input form/autosave untuk N/A. */
    public const RATING_NA = 'NA';

    /** Pilihan input `rating` (string) untuk template skala. */
    public const RATINGS = ['0', '1', '2', '3', '4', self::RATING_NA];

    /** Batas atas filter "Skor ≤ 2" (belum konsisten) pada template skala. */
    public const SCALE_LOW_MAX = 2;

    protected $fillable = [
        'supplier_audit_id',
        'supplier_audit_criterion_id',
        'parent_section_code_snapshot',
        'parent_section_title_snapshot',
        'section_code_snapshot',
        'section_title_snapshot',
        'sheet_number_snapshot',
        'criterion_number_snapshot',
        'sort_order_snapshot',
        'criterion_text_snapshot',
        'answer',
        'score',
    ];

    protected function casts(): array
    {
        return [
            'sheet_number_snapshot' => 'integer',
            'criterion_number_snapshot' => 'integer',
            'sort_order_snapshot' => 'integer',
            'score' => 'integer',
        ];
    }

    public function audit(): BelongsTo
    {
        return $this->belongsTo(SupplierAudit::class, 'supplier_audit_id');
    }

    public function criterion(): BelongsTo
    {
        return $this->belongsTo(SupplierAuditCriterion::class, 'supplier_audit_criterion_id');
    }

    /** Ya tanpa Score belum lengkap untuk submit (D3); skala lengkap bila sudah diberi skor atau N/A. */
    public function isComplete(): bool
    {
        return $this->answer === self::ANSWER_NO
            || $this->answer === self::ANSWER_NA
            || (in_array($this->answer, [self::ANSWER_YES, self::ANSWER_SCORED], true) && $this->score !== null);
    }

    /** Nilai input template skala: '0'–'4', 'NA', atau null bila belum diisi. */
    public function rating(): ?string
    {
        return match ($this->answer) {
            self::ANSWER_SCORED => $this->score === null ? null : (string) $this->score,
            self::ANSWER_NA => self::RATING_NA,
            default => null,
        };
    }

    public function isLowScale(): bool
    {
        return $this->answer === self::ANSWER_SCORED && $this->score !== null && $this->score <= self::SCALE_LOW_MAX;
    }

    /**
     * Rekap template skala, sama dengan rumus Excel Checklist Audit Subcont:
     * Maks. = 4 × (jumlah kriteria − N/A); Pencapaian = Σ skor ÷ Maks. (dibulatkan ke persen bulat),
     * kosong selama belum ada skor.
     *
     * @param  iterable<self>  $answers
     * @return array{scored:int, na:int, empty:int, total:int, max:int, achievement:?int}
     */
    public static function scaleTotals(iterable $answers): array
    {
        $rows = 0;
        $scored = 0;
        $na = 0;
        $total = 0;
        foreach ($answers as $answer) {
            $rows++;
            if ($answer->answer === self::ANSWER_NA) {
                $na++;
            } elseif ($answer->answer === self::ANSWER_SCORED && $answer->score !== null) {
                $scored++;
                $total += (int) $answer->score;
            }
        }
        $max = self::SCALE_MAX * ($rows - $na);

        return [
            'scored' => $scored,
            'na' => $na,
            'empty' => $rows - $scored - $na,
            'total' => $total,
            'max' => $max,
            'achievement' => $scored === 0 ? null : (int) round($total * 100 / max(1, $max)),
        ];
    }
}
