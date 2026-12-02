<?php

namespace App\Models;

use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FormDraftDocument extends Model
{
    use HasHashids;

    protected $fillable = [
        'form_draft_id',
        'field',
        'file_path',
        'original_filename',
        'mime_type',
        'file_size',
        'file_inspection_id',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
        ];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(FormDraft::class, 'form_draft_id');
    }
}
