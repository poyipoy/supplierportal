<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QuotationRevisionDraft extends Model
{
    protected $fillable = ['quotation_id', 'saved_by', 'payload'];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
