<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class SupplierAuditTemplate extends Model
{
    /**
     * Kode keluarga template checklist Supplier Audit. Nama historis: v1 = checklist ISO,
     * v2 = Checklist Audit Subcont. Versi aktif dipilih lewat is_active.
     */
    public const CODE_ISO = 'ISO_14001_9001_AGC_AFC';

    /** v1: Ya/Tidak, Ya diberi Score 1–5. */
    public const SCHEME_YES_NO = 'YES_NO_1_5';

    /** v2: Skor 0–4 atau N/A per kriteria; N/A dikeluarkan dari skor maksimum. */
    public const SCHEME_SCALE = 'SCALE_0_4_NA';

    public const SCHEMES = [self::SCHEME_YES_NO, self::SCHEME_SCALE];

    protected $fillable = ['code', 'version', 'title', 'scoring_scheme', 'is_active'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function usesScale(): bool
    {
        return $this->scoring_scheme === self::SCHEME_SCALE;
    }

    public function sections(): HasMany
    {
        return $this->hasMany(SupplierAuditSection::class)->orderBy('sort_order');
    }

    public function criteria(): HasManyThrough
    {
        return $this->hasManyThrough(SupplierAuditCriterion::class, SupplierAuditSection::class)
            ->orderBy('supplier_audit_criteria.sort_order');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public static function activeFor(string $code = self::CODE_ISO): ?self
    {
        return static::query()->active()->where('code', $code)->orderByDesc('version')->first();
    }
}
