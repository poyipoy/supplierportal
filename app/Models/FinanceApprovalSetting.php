<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceApprovalSetting extends Model
{
    public const SETTING_DEPT_HEAD_APPROVAL = 'dept_head_approval';

    protected $fillable = [
        'setting_key',
        'is_enabled',
        'payload',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'payload' => 'array',
            'updated_by' => 'integer',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

