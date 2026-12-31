<?php

namespace App\Models;

use App\Casts\QcInspectionStatusCast;
use App\Enums\QcInspectionStatus;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class QcInspection extends Model
{
    use HasFactory, HasHashids, SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_OK = 'ok';

    public const STATUS_NG = 'ng';

    protected $fillable = [
        'po_id',
        'shipment_id',
        'inspected_by',
        'status',
        'inspected_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => QcInspectionStatusCast::class,
            'inspected_at' => 'datetime',
        ];
    }

    public function statusEnum(): QcInspectionStatus
    {
        return QcInspectionStatus::tryFromWithLegacy($this->status ?? self::STATUS_PENDING);
    }

    // ─── Relationships ───

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'po_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by');
    }

    /** @return HasMany<QcItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(QcItem::class, 'inspection_id');
    }

    public function materialClaims(): HasMany
    {
        return $this->hasMany(MaterialClaim::class, 'inspection_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
