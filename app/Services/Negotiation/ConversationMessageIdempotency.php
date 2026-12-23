<?php

namespace App\Services\Negotiation;

use App\Exceptions\Negotiation\IdempotencyConflictException;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Handles client_message_id validation, replay lookup, and duplicate-key
 * recovery for conversation messages without double attachments or notifications.
 */
class ConversationMessageIdempotency
{
    public static function extractClientMessageId(Request $request): ?string
    {
        $raw = $request->input('client_message_id');
        if ($raw === null || $raw === '') {
            $header = $request->header('Idempotency-Key');
            $raw = is_string($header) && trim($header) !== '' ? $header : null;
        }

        return self::validateClientMessageId($raw);
    }

    public static function validateClientMessageId(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) || ! Str::isUuid(trim($raw))) {
            throw ValidationException::withMessages([
                'client_message_id' => __('negotiation.errors.invalid_client_message_id'),
            ]);
        }

        return strtolower(trim($raw));
    }

    /**
     * @param  Closure(Conversation, Message, array<int, string>&): void  $writeMessage
     * @param  (Closure(Message, Conversation): void)|null  $afterCommitNew
     * @param  array<string, mixed>|null  $payload
     * @return array{message: Message, replayed: bool}
     */
    public function sendOrReplay(
        Conversation $conversation,
        User $sender,
        ?string $clientMessageId,
        string $body,
        Closure $writeMessage,
        ?Closure $afterCommitNew = null,
        string $visibility = 'external',
        string $type = 'text',
        ?array $payload = null,
        ?int $offerVersionId = null,
    ): array {
        $writtenPaths = [];
        $lockedConversation = null;

        try {
            $result = DB::transaction(function () use (
                $conversation,
                $sender,
                $clientMessageId,
                $body,
                $writeMessage,
                $visibility,
                $type,
                $payload,
                $offerVersionId,
                &$writtenPaths,
                &$lockedConversation,
            ): array {
                // Serialize writes on the conversation so id cursor matches commit order.
                $lockedConversation = Conversation::query()
                    ->lockForUpdate()
                    ->findOrFail($conversation->getKey());
                Gate::forUser($sender)->authorize($visibility === 'internal' ? 'noteInternal' : 'message', $lockedConversation);

                if ($clientMessageId !== null) {
                    $existing = $this->findExistingLocked($lockedConversation->id, $sender->id, $clientMessageId);
                    if ($existing !== null) {
                        $this->assertMatchingBody($existing, $body, $visibility);

                        return [
                            'message' => $existing->load(['sender', 'attachments']),
                            'replayed' => true,
                        ];
                    }
                }

                $message = new Message;
                $message->forceFill([
                    'conversation_id' => $lockedConversation->id,
                    'sender_id' => $sender->id,
                    'body' => $body,
                    'type' => $type,
                    'visibility' => $visibility,
                    'client_message_id' => $clientMessageId,
                    'payload' => $payload,
                    'negotiation_offer_version_id' => $offerVersionId,
                ]);
                $message->save();

                $writeMessage($lockedConversation, $message, $writtenPaths);

                return [
                    'message' => $message->load(['sender', 'attachments']),
                    'replayed' => false,
                ];
            });
        } catch (Throwable $exception) {
            foreach ($writtenPaths as $path) {
                try {
                    Storage::disk('private')->delete($path);
                } catch (Throwable) {
                    // Best-effort cleanup of orphaned private files after rollback.
                }
            }

            if ($clientMessageId !== null && $exception instanceof QueryException && $this->isDuplicateKeyViolation($exception)) {
                $existing = Message::query()
                    ->where('conversation_id', $conversation->getKey())
                    ->where('sender_id', $sender->getKey())
                    ->where('client_message_id', $clientMessageId)
                    ->first();

                if ($existing !== null) {
                    Gate::forUser($sender)->authorize($visibility === 'internal' ? 'noteInternal' : 'message', $conversation);
                    $this->assertMatchingBody($existing, $body, $visibility);

                    return [
                        'message' => $existing->load(['sender', 'attachments']),
                        'replayed' => true,
                    ];
                }
            }

            throw $exception;
        }

        if (! $result['replayed'] && $afterCommitNew !== null && $lockedConversation instanceof Conversation) {
            $afterCommitNew($result['message'], $lockedConversation);
        }

        return $result;
    }

    private function findExistingLocked(int $conversationId, int $senderId, string $clientMessageId): ?Message
    {
        return Message::query()
            ->where('conversation_id', $conversationId)
            ->where('sender_id', $senderId)
            ->where('client_message_id', $clientMessageId)
            ->lockForUpdate()
            ->first();
    }

    private function assertMatchingBody(Message $existing, string $body, string $visibility): void
    {
        if ((string) $existing->body !== $body || $existing->visibility !== $visibility) {
            throw new IdempotencyConflictException(__('negotiation.errors.idempotency_key_reused'));
        }
    }

    private function isDuplicateKeyViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === '23000' && $driverCode === 1062;
    }
}
