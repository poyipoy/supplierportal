<?php

namespace App\Models;

use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $document_type enum widened by raw SQL migrations
 */
class LocalInvoiceDocument extends Model
{
    use HasHashids;

    /**
     * Batas berkas per tipe dokumen dalam satu revisi invoice. Invoice asli dan
     * faktur pajak dibatasi satu berkas karena nomor dokumennya diturunkan dari
     * nama berkas. PO juga satu berkas; GR dan tipe pendukung boleh beberapa.
     */
    public const MAX_FILES_PER_TYPE = [
        'invoice' => 1,
        'tax_invoice' => 1,
        'purchase_order' => 1,
        'goods_receipt' => 5,
        'delivery_note' => 5,
        'surat_jalan' => 5,
        'supporting' => 5,
    ];

    public const DEFAULT_MAX_FILES = 5;

    protected $fillable = [
        'local_invoice_id',
        'local_invoice_revision_id',
        'document_type',
        'file_path',
        'original_filename',
        'mime_type',
        'file_size',
        'uploaded_by',
        'file_inspection_id',
        'created_at',
        'updated_at',
    ];

    protected $hidden = [
        'file_path',
        'file_inspection_id',
    ];

    public static function maxFilesFor(string $type): int
    {
        return self::MAX_FILES_PER_TYPE[$type] ?? self::DEFAULT_MAX_FILES;
    }

    /**
     * Tipe berkas tunggal: unggahan baru menggantikan berkas tersimpan, bukan
     * ditambahkan di sampingnya.
     */
    public static function replacesOnUpload(string $type): bool
    {
        return self::maxFilesFor($type) === 1;
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(LocalInvoice::class, 'local_invoice_id');
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(LocalInvoiceRevision::class, 'local_invoice_revision_id');
    }

    public function getFormattedFileSizeAttribute(): string
    {
        if (! $this->file_size) {
            return '';
        }
        if ($this->file_size >= 1048576) {
            return number_format($this->file_size / 1048576, 1).' MB';
        }

        return number_format($this->file_size / 1024, 1).' KB';
    }
}
