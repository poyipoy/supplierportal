<?php

namespace App\Services;

use App\Jobs\RelayNegotiationEvent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\Negotiation\ConversationMessageIdempotency;
use App\Services\Negotiation\NegotiationDecisionService;
use App\Support\ConversationPresenter;
use App\Support\Procurement\SealedOffers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ConversationMessageService
{
    public function __construct(
        private readonly FileInspectionService $fileInspection,
        private readonly NegotiationDecisionService $negotiationDecisions,
    ) {}

    public function sendMessage(Conversation $conversation, Request $request, string $body): Message
    {
        $visibility = $request->validate(['visibility' => 'sometimes|in:external,internal'])['visibility'] ?? 'external';
        $result = app(ConversationMessageIdempotency::class)->sendOrReplay(
            $conversation,
            $request->user(),
            ConversationMessageIdempotency::extractClientMessageId($request),
            $body,
            function (Conversation $locked, Message $message, array &$written) use ($request, $visibility): void {
                $this->storeAttachments($message, $request, $written);
                if ($visibility === 'external') {
                    $locked->markWaitingForPartner($request->user());
                }
                RelayNegotiationEvent::enqueueForMessage($message, actor: $request->user());
            },
            visibility: $visibility,
        );

        return $result['message'];
    }

    /**
     * @param  array{action: string, note: string}  $validated
     */
    public function executeQuickAction(Conversation $conversation, array $validated, Request $request): Message
    {
        $quotation = ConversationPresenter::relatedQuotation($conversation);

        if (! $quotation) {
            throw ValidationException::withMessages([
                'action' => __('notifications.conversation.no_quotation'),
            ]);
        }
        $primary = $quotation->negotiationThread?->conversation_id;
        abort_if($primary !== null && (int) $primary !== (int) $conversation->id, 403);

        $note = $validated['note'];

        if (in_array($validated['action'], ['request_price_revision', 'reject_quotation'], true) && $note === '') {
            throw ValidationException::withMessages([
                'note' => __('notifications.conversation.note_required'),
            ]);
        }

        $decision = match ($validated['action']) {
            'request_price_revision' => $this->negotiationDecisions->requestRevision($quotation, $request, $note, $conversation),
            'accept_quotation' => $this->negotiationDecisions->accept($quotation, $request, conversation: $conversation),
            'reject_quotation' => $this->negotiationDecisions->reject($quotation, $request, $note, $conversation),
            default => null,
        };
        if ($decision !== null) {
            return $decision['message'];
        }

        $message = DB::transaction(function () use ($conversation, $quotation, $validated, $note, $request) {
            $pr = PurchaseRequisition::whereKey($quotation->pr_id)->lockForUpdate()->firstOrFail();
            SealedOffers::assertOpened($pr);
            $quotation = Quotation::whereKey($quotation->id)->where('pr_id', $pr->id)
                ->lockForUpdate()->firstOrFail();
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            Gate::forUser($request->user())->authorize('decide', $conversation);
            $actionLabel = $validated['action'] === 'request_validity_extension'
                ? __('notifications.conversation.extend_validity', ['pr_number' => $pr->pr_number ?? '#'.$pr->id])
                : __('notifications.conversation.confirm_delivery', ['pr_number' => $pr->pr_number ?? '#'.$pr->id]);

            $message = $this->sendActionMessage($conversation, $actionLabel, $note);
            RelayNegotiationEvent::enqueueLegacyQuotationAction($quotation, 'negotiation_message', actor: $request->user(), conversation: $conversation, message: $message);

            return $message;
        });

        return $message;
    }

    /**
     * @param  array<int, string>  $written
     */
    private function storeAttachments(Message $message, Request $request, array &$written): void
    {
        foreach ($request->file('attachments', []) as $file) {
            $path = 'attachments/'.now()->format('Y/m').'/'.$file->hashName(); // biz-time:ignore storage path
            $stored = $this->fileInspection->storeUpload($file, 'chat', $path, 'attachments');
            $written[] = $stored['file_path'];

            $message->attachments()->create([
                'file_path' => $stored['file_path'],
                'file_name' => $stored['file_name'],
                'file_type' => $stored['file_type'],
                'file_inspection_id' => $stored['file_inspection_id'],
                'uploaded_by' => auth()->id(),
            ]);
        }
    }

    private function sendActionMessage(Conversation $conversation, string $body, string $note = ''): Message
    {
        if ($note !== '') {
            $body = __('notifications.conversation.with_note', ['message' => $body, 'note' => $note]);
        }

        $message = $conversation->messages()->create([
            'sender_id' => auth()->id(),
            'body' => $body,
        ]);

        $conversation->forceFill([
            'status' => Conversation::STATUS_WAITING_SUPPLIER,
            'resolved_at' => null,
        ])->save();

        return $message;
    }
}
