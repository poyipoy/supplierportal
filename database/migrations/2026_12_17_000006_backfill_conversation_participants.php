<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Participants and read positions for the conversations that already exist,
 * 500 conversations at a time.
 *
 * Safe to run again: members are inserted once, and a read position only ever
 * moves forward. NEG-13 can rerun up() to catch up on conversations and reads
 * that happened while only messages.read_at was being written.
 */
return new class extends Migration
{
    private const CHUNK = 500;

    public function up(): void
    {
        DB::table('conversations')->select('id')->chunkById(self::CHUNK, function (Collection $conversations): void {
            $ids = $conversations->pluck('id')->all();

            $this->insertOwners($ids, 'purchasing_user_id', 'BUYER', true);
            $this->insertOwners($ids, 'supplier_user_id', 'SUPPLIER', false);
            $this->advanceReadPositions($ids);
        });
    }

    public function down(): void
    {
        // Nothing to undo: the rows go with the table in the previous migration.
    }

    /** @param  list<int>  $conversationIds */
    private function insertOwners(array $conversationIds, string $userColumn, string $side, bool $canDecide): void
    {
        DB::table('conversation_participants')->insertOrIgnoreUsing(
            ['conversation_id', 'user_id', 'side', 'role', 'can_decide', 'joined_at'],
            DB::table('conversations')
                ->whereIn('id', $conversationIds)
                ->selectRaw("id, {$userColumn}, ?, 'OWNER', ?, COALESCE(created_at, CURRENT_TIMESTAMP)", [$side, (int) $canDecide]),
        );
    }

    /**
     * The newest message of the other party that was read, but never past one
     * that is still unread: a single pointer cannot express a gap, and showing a
     * read message again is safer than hiding an unread one.
     *
     * @param  list<int>  $conversationIds
     */
    private function advanceReadPositions(array $conversationIds): void
    {
        $placeholders = implode(',', array_fill(0, count($conversationIds), '?'));

        DB::update(<<<SQL
            UPDATE conversation_participants AS p
            SET p.last_read_message_id = NULLIF(GREATEST(
                COALESCE(p.last_read_message_id, 0),
                COALESCE((
                    SELECT MAX(seen.id) FROM messages AS seen
                    WHERE seen.conversation_id = p.conversation_id
                        AND seen.sender_id <> p.user_id
                        AND seen.read_at IS NOT NULL
                        AND seen.id < COALESCE((
                            SELECT MIN(unseen.id) FROM messages AS unseen
                            WHERE unseen.conversation_id = p.conversation_id
                                AND unseen.sender_id <> p.user_id
                                AND unseen.read_at IS NULL
                        ), 9223372036854775807)
                ), 0)
            ), 0)
            WHERE p.conversation_id IN ({$placeholders})
            SQL, $conversationIds);
    }
};
