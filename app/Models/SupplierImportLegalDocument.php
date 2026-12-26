<?php

namespace App\Models;

use App\Support\BusinessTime;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class SupplierImportLegalDocument extends Model
{
    use HasHashids;

    public const TYPE_BUSINESS_LICENSE = 'business_license';

    public const TYPE_EXPORT_LICENSE = 'export_license';

    public const TYPE_ISO_CERTIFICATE = 'iso_certificate';

    /** @var list<string> */
    public const DOC_TYPES = [
        self::TYPE_BUSINESS_LICENSE,
        self::TYPE_EXPORT_LICENSE,
        self::TYPE_ISO_CERTIFICATE,
    ];

    /** @var array<string, int> */
    public const DOC_POINTS = [
        self::TYPE_BUSINESS_LICENSE => 70,
        self::TYPE_EXPORT_LICENSE => 20,
        self::TYPE_ISO_CERTIFICATE => 10,
    ];

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_VERIFIED = 'VERIFIED';

    public const STATUS_REJECTED = 'REJECTED';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_VERIFIED,
        self::STATUS_REJECTED,
    ];

    protected $fillable = [
        'supplier_id',
        'doc_type',
        'document_number',
        'expires_at',
        'status',
        'attachment_id',
        'uploaded_by',
        'uploaded_by_role',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'date',
            'reviewed_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supplier_id');
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'attachment_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    public function isExpiredOn(?string $evaluationDate = null): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        $date = $evaluationDate ?? BusinessTime::today()->toDateString();

        return $this->expires_at->toDateString() < $date;
    }

    public function isActiveOn(?string $evaluationDate = null): bool
    {
        return $this->isVerified() && ! $this->isExpiredOn($evaluationDate);
    }

    public function scopeForSupplier(Builder $query, int $supplierId): Builder
    {
        return $query->where('supplier_id', $supplierId);
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_VERIFIED);
    }

    public static function pointsFor(string $docType): int
    {
        return self::DOC_POINTS[$docType] ?? 0;
    }
}
