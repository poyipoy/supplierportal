<?php

namespace App\Models;

use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessHoliday extends Model
{
    use HasHashids;

    public const TYPE_NATIONAL = 'national';

    public const TYPE_JOINT_LEAVE = 'joint_leave';

    public const TYPE_COMPANY = 'company';

    /** Must match the business_holidays_type_chk CHECK constraint. */
    public const TYPES = [self::TYPE_NATIONAL, self::TYPE_JOINT_LEAVE, self::TYPE_COMPANY];

    protected $fillable = ['date', 'name', 'type', 'is_closed', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'is_closed' => 'boolean',
        ];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
