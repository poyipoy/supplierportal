<?php

namespace App\Exports;

use App\Contracts\GeneratesWorkbook;
use App\Contracts\TracksExportProgress;
use App\Exports\Concerns\InteractsWithExportProgress;
use App\Models\Attachment;
use App\Models\Message;
use App\Models\NegotiationThread;
use App\Models\User;
use App\Services\FileSecurity\FileAccessGuard;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\Negotiation\NegotiationAuditVerifier;
use App\Support\BusinessTime;
use App\Support\SpreadsheetCellSanitizer;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class NegotiationEvidenceExport implements GeneratesWorkbook, HasLocalePreference, TracksExportProgress
{
    use InteractsWithExportProgress;

    public function __construct(
        private readonly int $threadId,
        private readonly int $actorId,
        private readonly string $role,
        private readonly bool $includeInternal,
    ) {}

    public function progressTotalRows(): int
    {
        return 5;
    }

    public function authorize(): NegotiationThread
    {
        $actor = User::findOrFail($this->actorId);
        $thread = NegotiationThread::findOrFail($this->threadId);
        abort_unless($actor->role === $this->role && $actor->can('evidence', $thread), 403);
        abort_unless(app(MenuAccessService::class)->canAccessRoute($actor, $actor->isAdmin() ? 'admin.negotiations.index' : 'negotiations.evidence.store'), 403);
        abort_if($this->includeInternal && $actor->isSupplier(), 403);

        return $thread;
    }

    public function render(): Spreadsheet
    {
        return DB::transaction(function () {
            $thread = $this->authorize();
            $verdict = app(NegotiationAuditVerifier::class)->verifyThread($thread);
            $book = new Spreadsheet;
            $summary = $book->getActiveSheet()->setTitle('Ringkasan');
            $integrity = match ($verdict['status']) {
                'valid' => 'Rantai audit utuh',
                'unaudited' => 'Belum diaudit',
                default => 'Rantai audit tidak utuh mulai seq '.($verdict['first_broken_seq'] ?? '-'),
            };
            $this->row($summary, 1, ['Nomor PR', $thread->purchaseRequisition?->pr_number]);
            $this->row($summary, 2, ['Verifikasi', $integrity]);
            $this->row($summary, 3, ['Hash kepala', $thread->audit_head_hash]);
            $this->row($summary, 4, ['Dibuat', BusinessTime::format(now())]);
            $this->row($summary, 5, ['Status', $thread->effectiveStatus()->value]);
            $this->row($summary, 6, ['Versi disepakati', $thread->agreed_offer_version]);
            $this->row($summary, 7, ['Supplier', $thread->supplier?->name]);
            $this->row($summary, 8, ['Pemeriksaan versi', $verdict['broken_offer_version'] ?? null, $verdict['reason'] ?? null]);
            $versions = $book->createSheet()->setTitle('Versi');
            $lines = $book->createSheet()->setTitle('Baris Versi');
            $this->row($versions, 1, ['Versi', 'Pihak', 'Jenis', 'Versi dasar', 'Mata uang', 'Nilai', 'Nilai IDR', 'Termin', 'Pengiriman', 'Berlaku sampai', 'Catatan', 'Hash', 'Waktu']);
            $this->row($lines, 1, ['Versi', 'Material', 'Bentuk', 'Qty', 'Harga/kg', 'Berat/pcs', 'Jumlah', 'Dimensi', 'Catatan']);
            $v = $l = 1;
            foreach ($thread->versions()->with('lines')->orderBy('offer_version')->lazy(25) as $version) {
                $this->row($versions, ++$v, [$version->offer_version, $version->party, $version->kind, $version->basis_offer_version,
                    $version->currency, $version->total_amount, $version->total_amount_idr, $version->payment_terms,
                    $version->estimated_delivery?->toDateString(), $version->validity_period?->toDateString(), $version->note,
                    $version->content_hash, BusinessTime::format($version->created_at)]);
                foreach ($version->lines as $line) {
                    $this->row($lines, ++$l, [$version->offer_version, $line->material_name, $line->shape, $line->qty,
                        $line->price_per_kg, $line->weight_per_unit, $line->amount, json_encode($line->dimensions, JSON_THROW_ON_ERROR), $line->notes]);
                }
            }

            $chat = $book->createSheet()->setTitle('Percakapan');
            $this->row($chat, 1, ['Waktu', 'Pengirim', 'Kanal', 'Pesan', 'Lampiran dan SHA-256']);
            $i = 1;
            $messages = Message::where('conversation_id', $thread->conversation_id)->with(['sender', 'attachments.fileInspection'])
                ->when(! $this->includeInternal, fn ($query) => $query->where('visibility', 'external'));
            foreach ($messages->lazyById(200) as $message) {
                $attachments = $message->attachments->map(fn ($attachment) => $attachment->file_name.' '.$this->attachmentHash($attachment))->implode("\n");
                $this->row($chat, ++$i, [BusinessTime::format($message->created_at), $message->type === 'system' ? 'Sistem' : $message->sender?->name, $message->visibility, $message->body, $attachments]);
            }

            $audit = $book->createSheet()->setTitle('Jejak Audit');
            $admin = $this->role === 'admin';
            $this->row($audit, 1, ['Seq', 'Waktu', 'Kejadian', 'Versi', 'Pihak', 'Hash', 'Hash sebelumnya', 'ID kunci',
                ...($this->role !== 'supplier' ? ['Pelaku', 'Peran'] : []),
                ...($this->includeInternal ? ['Payload'] : []),
                ...($admin ? ['IP', 'User agent', 'Referensi sesi', 'Perangkat'] : [])]);
            $events = $thread->auditEvents()->orderBy('seq');
            if (! $this->includeInternal) {
                $events->whereIn('event', ['baseline_created', 'offer_submitted', 'revision_requested', 'counter_sent', 'counter_replaced', 'offer_held', 'counter_accepted', 'deal_agreed', 'deal_rejected', 'offer_expired']);
            }
            $i = 1;
            foreach ($events->cursor() as $event) {
                $this->row($audit, ++$i, [$event->seq, BusinessTime::format($event->occurred_at), $event->event, $event->offer_version, $event->actor_side, $event->event_hash, $event->prev_hash, $event->hash_key_id,
                    ...($this->role !== 'supplier' ? [$event->actor_name, $event->actor_role] : []),
                    ...($this->includeInternal ? [json_encode($event->payload, JSON_THROW_ON_ERROR)] : []),
                    ...($admin ? [$event->ip_address, $event->user_agent, $event->session_ref, $event->device_hash] : [])]);
            }

            foreach ($book->getAllSheets() as $sheet) {
                $sheet->getDefaultColumnDimension()->setWidth(26);
                $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getFont()->setBold(true);
                $sheet->freezePane('A2');
            }

            return $book;
        });
    }

    private function row(Worksheet $sheet, int $index, array $values): void
    {
        foreach ($values as $column => $value) {
            $sheet->setCellValueExplicit([$column + 1, $index], SpreadsheetCellSanitizer::text($value), DataType::TYPE_STRING);
        }
    }

    private function attachmentHash(Attachment $attachment): string
    {
        try {
            app(FileAccessGuard::class)->assertReadable($attachment);

            return hash_file('sha256', Storage::disk('private')->path($attachment->file_path)) ?: 'Tidak tersedia';
        } catch (HttpExceptionInterface) {
            return 'Tidak tersedia';
        }
    }

    public function generateWorkbook(string $path, string $disk): void
    {
        $book = $this->render();
        $stream = tmpfile();
        if (! $stream) {
            throw new RuntimeException('Cannot create temporary workbook.');
        }
        try {
            (new Xlsx($book))->save($stream);
            rewind($stream);
            if (! Storage::disk($disk)->put($path, $stream)) {
                throw new RuntimeException('Workbook could not be stored.');
            }
        } finally {
            fclose($stream);
            $book->disconnectWorksheets();
        }
    }
}
