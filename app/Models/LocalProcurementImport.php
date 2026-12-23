<?php

namespace App\Models;

use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class LocalProcurementImport extends Model
{
    use HasHashids;

    public const ACTIVE = ['QUEUED', 'READING', 'VALIDATING', 'READY', 'IMPORTING'];

    public const TERMINAL = ['READY', 'VALIDATION_FAILED', 'FAILED', 'COMPLETED'];

    public const KINDS = ['PO', 'GR'];

    /** Work the imports worker still has to finish, including the stage it is running now. */
    public const QUEUE_WORK = ['QUEUED', 'READING', 'VALIDATING', 'IMPORTING'];

    protected $fillable = [
        'user_id',
        'kind',
        'locale',
        'status',
        'token_hash',
        'checksum',
        'original_filename',
        'attempt',
        'processed_rows',
        'source_rows',
        'summary',
        'warnings',
        'failure',
        'lease_expires_at',
        'owner_job_key',
        'expires_at',
        'finished_at',
        'cleaned_at',
        'queued_at',
        'stage_metrics',
        'created_at',
        'updated_at',
    ];

    protected $hidden = [
        'token_hash',
        'owner_job_key',
        'failure',
    ];

    protected function casts(): array
    {
        return ['summary' => 'array', 'warnings' => 'array', 'lease_expires_at' => 'datetime',
            'expires_at' => 'datetime', 'finished_at' => 'datetime', 'cleaned_at' => 'datetime',
            'queued_at' => 'datetime', 'stage_metrics' => 'array'];
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
