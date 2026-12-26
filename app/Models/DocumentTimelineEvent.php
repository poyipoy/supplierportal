<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only status history of procurement documents. Rows are inserted,
 * never updated or deleted through the application.
 */
class DocumentTimelineEvent extends Model
{
    public const SUBJECT_PR = 'pr';

    public const SUBJECT_QUOTATION = 'quotation';

    public const SUBJECT_PO = 'po';

    public const SUBJECT_SHIPMENT = 'shipment';

    public const SUBJECT_QC = 'qc';

    public const SUBJECT_CLAIM = 'claim';

    public const CREATED = 'created';

    public const STATUS_CHANGED = 'status_changed';

    public $timestamps = false;

    /** The default format would drop the microseconds that keep the order. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'subject_type', 'subject_id', 'event', 'from_status', 'to_status',
        'actor_id', 'reason', 'context', 'occurred_at',
    ];

    protected function casts(): array
    {
        return ['context' => 'array', 'occurred_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Timeline events are append-only.'));
        static::deleting(fn () => throw new LogicException('Timeline events are append-only.'));
    }
}
