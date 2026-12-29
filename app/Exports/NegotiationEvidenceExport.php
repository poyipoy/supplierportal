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
            $t = static fn (string $key, array $replace = []): string => __('negotiation_workspace.evidence.'.$key, $replace);
            $summary = $book->getActiveSheet()->setTitle($t('sheet_summary'));
            $integrity = match ($verdict['status']) {
                'valid' => $t('audit_valid'),
                'unaudited' => $t('audit_unaudited'),
                default => $t('audit_broken', ['seq' => $verdict['first_broken_seq'] ?? '-']),
            };
            $this->row($summary, 1, [$t('pr_number'), $thread->purchaseRequisition?->pr_number]);
            $this->row($summary, 2, [$t('verification'), $integrity]);
            $this->row($summary, 3, [$t('record_code'), $thread->audit_head_hash]);
            $this->row($summary, 4, [$t('created_at'), BusinessTime::format(now())]);
            $this->row($summary, 5, [$t('status'), $thread->effectiveStatus()->value]);
            $this->row($summary, 6, [$t('agreed_version'), $thread->agreed_offer_version]);
            $this->row($summary, 7, [$t('supplier'), $thread->supplier?->name]);
            $this->row($summary, 8, [$t('version_check'), $verdict['broken_offer_version'] ?? null, $verdict['reason'] ?? null]);
            $versions = $book->createSheet()->setTitle($t('sheet_versions'));
            $lines = $book->createSheet()->setTitle($t('sheet_lines'));
            $this->row($versions, 1, [
                $t('col_version'), $t('col_party'), $t('col_kind'), $t('col_basis_version'),
                $t('col_currency'), $t('col_amount'), $t('col_amount_idr'), $t('col_terms'),
                $t('col_delivery'), $t('col_valid_until'), $t('col_note'), $t('col_record_code'), $t('col_time'),
            ]);
            $this->row($lines, 1, [
                $t('col_version'), $t('col_material'), $t('col_shape'), $t('col_qty'),
                $t('col_price_kg'), $t('col_weight_unit'), $t('col_line_total'), $t('col_dimensions'), $t('col_note'),
            ]);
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

            $chat = $book->createSheet()->setTitle($t('sheet_messages'));
            $this->row($chat, 1, [$t('col_time'), $t('col_sender'), $t('col_channel'), $t('col_message'), $t('col_attachments')]);
            $i = 1;
            $messages = Message::where('conversation_id', $thread->conversation_id)->with(['sender', 'attachments.fileInspection'])
                ->when(! $this->includeInternal, fn ($query) => $query->where('visibility', 'external'));
            foreach ($messages->lazyById(200) as $message) {
                $attachments = $message->attachments->map(fn ($attachment) => $attachment->file_name.' '.$this->attachmentHash($attachment))->implode("\n");
                $this->row($chat, ++$i, [BusinessTime::format($message->created_at), $message->type === 'system' ? $t('system_sender') : $message->sender?->name, $message->visibility, $message->body, $attachments]);
            }

            $audit = $book->createSheet()->setTitle($t('sheet_audit'));
            $admin = $this->role === 'admin';
            $this->row($audit, 1, [$t('col_seq'), $t('col_time'), $t('col_event'), $t('col_version'), $t('col_party'), $t('col_record_code'), $t('col_prev_code'), $t('col_key_id'),
                ...($this->role !== 'supplier' ? [$t('col_actor'), $t('col_role')] : []),
                ...($this->includeInternal ? [$t('col_details')] : []),
                ...($admin ? [$t('col_ip'), $t('col_browser'), $t('col_session_ref'), $t('col_device')] : [])]);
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
