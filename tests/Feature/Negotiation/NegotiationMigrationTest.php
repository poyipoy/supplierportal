<?php

namespace Tests\Feature\Negotiation;

use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use Closure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

/**
 * NEG-05 and NEG-06 schema contract. DDL commits implicitly, so this class does
 * not use RefreshDatabase: the schema is migrated once, data-only tests run in a
 * transaction that is rolled back, and a test that runs DDL forces a fresh
 * migration for whichever test follows it.
 */
#[Group('schema-migration')]
class NegotiationMigrationTest extends TestCase
{
    use ProcurementFixtures;

    private const CORE_MIGRATION = 'migrations/2026_12_17_000004_create_negotiation_core_tables.php';

    private const CORE_TABLES = [
        'negotiation_threads',
        'negotiation_offer_versions',
        'negotiation_offer_version_lines',
        'negotiation_audit_events',
        'negotiation_settings',
    ];

    private const CHAT_MIGRATION = 'migrations/2026_12_17_000005_add_conversation_participants_and_message_channels.php';

    private const PO_PIVOT_MIGRATION = 'migrations/2026_12_18_000020_add_negotiation_offer_version_id_to_po_quotations.php';

    private const BACKFILL_MIGRATION = 'migrations/2026_12_17_000006_backfill_conversation_participants.php';

    /** MySQL 8 reports 3819 for a violated CHECK, MariaDB reports 4025. */
    private const CHECK_VIOLATION = [3819, 4025];

    private const DUPLICATE_KEY = [1062];

    private const ROW_IS_REFERENCED = [1451];

    private static bool $schemaReady = false;

    private bool $hasActors = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::selectOne('SELECT DATABASE() AS db')->db !== 'adasi_portal_test') {
            throw new RuntimeException('Migration verification requires adasi_portal_test.');
        }

        if (! self::$schemaReady) {
            $this->artisan('migrate:fresh')->assertSuccessful();
            self::$schemaReady = true;
        }

        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    // ─── NEG-05: core tables ───

    public function test_core_tables_expose_the_contract_columns_keys_and_indexes(): void
    {
        $this->assertContains(DB::getDriverName(), ['mysql', 'mariadb']);

        $columns = [
            'negotiation_threads' => [
                'id', 'quotation_id', 'pr_id', 'supplier_id', 'conversation_id', 'status', 'turn',
                'turn_started_at', 'current_offer_version', 'validity_until', 'response_due_date',
                'approval_requested_by', 'approval_requested_at', 'agreed_offer_version', 'agreed_by',
                'agreed_at', 'audit_seq', 'audit_head_hash', 'created_at', 'updated_at',
            ],
            'negotiation_offer_versions' => [
                'id', 'negotiation_thread_id', 'offer_version', 'party', 'kind', 'basis_offer_version',
                'currency', 'exchange_rate_id', 'rate_to_idr', 'payment_terms', 'note',
                'estimated_delivery', 'validity_period', 'response_due_date', 'total_amount',
                'total_amount_idr', 'content_hash', 'created_by', 'created_by_name', 'created_at',
            ],
            'negotiation_offer_version_lines' => [
                'id', 'negotiation_offer_version_id', 'pr_item_id', 'material_name', 'shape',
                'requested_qty', 'is_available', 'qty', 'price_per_kg', 'weight_per_unit',
                'total_weight_kg', 'amount', 'dimensions', 'notes',
            ],
            'negotiation_audit_events' => [
                'id', 'negotiation_thread_id', 'seq', 'event', 'offer_version', 'actor_id', 'actor_name',
                'actor_side', 'actor_role', 'session_ref', 'device_hash', 'ip_address', 'user_agent',
                'idempotency_key', 'request_fingerprint', 'payload', 'prev_hash', 'event_hash',
                'hash_key_id', 'occurred_at',
            ],
            'negotiation_settings' => [
                'id', 'setting_key', 'is_enabled', 'payload', 'updated_by', 'created_at', 'updated_at',
            ],
        ];

        foreach ($columns as $table => $expected) {
            $this->assertEqualsCanonicalizing($expected, Schema::getColumnListing($table), $table);
        }

        $this->assertIndexes([
            'negotiation_threads' => [
                'quotation_id' => true,
                'conversation_id' => true,
                'status,turn,turn_started_at' => false,
                'supplier_id,status' => false,
                'status,response_due_date' => false,
                'status,validity_until' => false,
            ],
            'negotiation_offer_versions' => ['negotiation_thread_id,offer_version' => true],
            'negotiation_offer_version_lines' => ['negotiation_offer_version_id,pr_item_id' => true],
            'negotiation_audit_events' => [
                'negotiation_thread_id,seq' => true,
                'actor_id,idempotency_key' => true,
            ],
            'negotiation_settings' => ['setting_key' => true],
        ]);

        $this->assertSame([
            'negotiation_audit_events.negotiation_thread_id' => 'RESTRICT',
            'negotiation_offer_version_lines.negotiation_offer_version_id' => 'RESTRICT',
            'negotiation_offer_versions.created_by' => 'RESTRICT',
            'negotiation_offer_versions.exchange_rate_id' => 'RESTRICT',
            'negotiation_offer_versions.negotiation_thread_id' => 'RESTRICT',
            'negotiation_settings.updated_by' => 'SET NULL',
            'negotiation_threads.agreed_by' => 'RESTRICT',
            'negotiation_threads.approval_requested_by' => 'RESTRICT',
            'negotiation_threads.conversation_id' => 'RESTRICT',
            'negotiation_threads.pr_id' => 'RESTRICT',
            'negotiation_threads.quotation_id' => 'RESTRICT',
            'negotiation_threads.supplier_id' => 'RESTRICT',
        ], $this->deleteRules(self::CORE_TABLES));
    }

    public function test_thread_checks_and_uniqueness_reject_invalid_states(): void
    {
        $quotation = $this->quotationFixture();
        $second = $this->quotationFixture();

        // Lower case must fail too: PHP compares these values case-sensitively.
        foreach (['DRAFT', 'UNKNOWN', 'submitted'] as $status) {
            $this->assertRejected(self::CHECK_VIOLATION, fn () => $this->insertThread($quotation, ['status' => $status]), $status);
        }

        foreach ([
            'open status without a turn holder' => ['status' => 'SUBMITTED', 'turn' => 'NONE'],
            'unknown turn' => ['turn' => 'EVERYONE'],
            'closed status with a turn holder' => ['status' => 'REJECTED', 'turn' => 'BUYER'],
            'agreed version on an open thread' => ['agreed_offer_version' => 1],
            'agreed thread without a version' => ['status' => 'AGREED', 'turn' => 'NONE'],
            'approval requester without a time' => ['approval_requested_by' => $this->purchasing->id],
            'approval time without a requester' => ['approval_requested_at' => now()],
        ] as $case => $overrides) {
            $this->assertRejected(self::CHECK_VIOLATION, fn () => $this->insertThread($quotation, $overrides), $case);
        }

        foreach (['SUBMITTED', 'COUNTERED', 'PENDING_APPROVAL', 'EXPIRED'] as $status) {
            $threadId = $this->insertThread($quotation, ['status' => $status]);
            DB::table('negotiation_threads')->where('id', $threadId)->delete();
        }

        $this->insertThread($second, ['status' => 'REJECTED', 'turn' => 'NONE']);
        $this->insertThread($quotation, ['status' => 'AGREED', 'turn' => 'NONE', 'agreed_offer_version' => 1]);

        $this->assertRejected(self::DUPLICATE_KEY, fn () => $this->insertThread($quotation), 'two threads for one quotation');
        $this->assertRejected(
            self::ROW_IS_REFERENCED,
            fn () => DB::table('quotations')->where('id', $quotation->id)->delete(),
            'a quotation with a thread cannot be hard deleted',
        );
    }

    public function test_version_line_audit_and_setting_rows_are_constrained(): void
    {
        $quotation = $this->quotationFixture();
        $threadId = $this->insertThread($quotation);
        $versionId = $this->insertVersion($threadId);

        foreach ([
            'unknown party' => ['offer_version' => 2, 'party' => 'ADMIN'],
            'unknown kind' => ['offer_version' => 2, 'kind' => 'guess'],
            'only a baseline may lack an author' => ['offer_version' => 2, 'created_by' => null],
        ] as $case => $overrides) {
            $this->assertRejected(self::CHECK_VIOLATION, fn () => $this->insertVersion($threadId, $overrides), $case);
        }

        $this->insertVersion($threadId, ['offer_version' => 2, 'kind' => 'baseline', 'created_by' => null, 'created_by_name' => null]);
        $this->assertRejected(self::DUPLICATE_KEY, fn () => $this->insertVersion($threadId), 'same version number twice');
        $this->assertRejected(
            self::ROW_IS_REFERENCED,
            fn () => DB::table('negotiation_threads')->where('id', $threadId)->delete(),
            'a thread with versions cannot be deleted',
        );

        $prItemId = $quotation->items->first()->pr_item_id;
        $this->insertLine($versionId, $prItemId);
        $this->assertRejected(self::DUPLICATE_KEY, fn () => $this->insertLine($versionId, $prItemId), 'one line per PR item');
        $this->assertRejected(
            self::ROW_IS_REFERENCED,
            fn () => DB::table('negotiation_offer_versions')->where('id', $versionId)->delete(),
            'a version with lines cannot be deleted',
        );

        $key = '6f1c1b0e-8c0e-4a1a-9a53-0d6c2a4b9e11';
        // actor_id has no foreign key: deleting a user must not rewrite a hashed row.
        $this->insertAudit($threadId, ['seq' => 1, 'actor_id' => 999999, 'idempotency_key' => $key]);
        $this->insertAudit($threadId, ['seq' => 2, 'actor_id' => null, 'actor_side' => 'SYSTEM']);
        $this->insertAudit($threadId, ['seq' => 3, 'actor_id' => null, 'actor_side' => 'SYSTEM']);
        $this->insertAudit($threadId, ['seq' => 4, 'actor_id' => 999998, 'idempotency_key' => $key]);

        $this->assertRejected(self::CHECK_VIOLATION, fn () => $this->insertAudit($threadId, ['seq' => 5, 'actor_side' => 'ADMIN']), 'unknown side');
        $this->assertRejected(self::DUPLICATE_KEY, fn () => $this->insertAudit($threadId, ['seq' => 1]), 'sequence reused');
        $this->assertRejected(
            self::DUPLICATE_KEY,
            fn () => $this->insertAudit($threadId, ['seq' => 6, 'actor_id' => 999999, 'idempotency_key' => $key]),
            'idempotency key reused by the same actor',
        );

        $setting = ['setting_key' => 'approval', 'is_enabled' => false, 'created_at' => now(), 'updated_at' => now()];
        DB::table('negotiation_settings')->insert($setting);
        $this->assertRejected(self::DUPLICATE_KEY, fn () => DB::table('negotiation_settings')->insert($setting), 'one row per setting');
    }

    public function test_core_migration_reverses_and_reapplies_on_empty_tables(): void
    {
        $this->beginSchemaChange();
        $core = $this->migration(self::CORE_MIGRATION);

        // messages and po_quotations point at the version table, so they go first.
        $this->migration(self::PO_PIVOT_MIGRATION)->down();
        $this->migration(self::CHAT_MIGRATION)->down();
        $core->down();
        foreach (self::CORE_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }

        $core->up();
        foreach (self::CORE_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }

        $quotation = $this->quotationFixture();
        $this->assertRejected(self::CHECK_VIOLATION, fn () => $this->insertThread($quotation, ['status' => 'DRAFT']), 'CHECK restored');
    }

    public function test_core_rollback_refuses_while_an_offer_version_exists(): void
    {
        $this->beginSchemaChange();
        $this->insertVersion($this->insertThread($this->quotationFixture()));

        $this->assertCoreRollbackRefused();
        $this->assertSame(1, DB::table('negotiation_offer_versions')->count());
    }

    public function test_core_rollback_refuses_while_an_audit_event_exists(): void
    {
        $this->beginSchemaChange();
        // quotationFixture() creates the actors before the thread is written.
        $this->insertAudit($this->insertThread($this->quotationFixture()));

        $this->assertCoreRollbackRefused();
        $this->assertSame(1, DB::table('negotiation_audit_events')->count());
    }

    // ─── NEG-06: participants and message channels ───

    public function test_participant_and_message_schema_matches_the_contract(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'conversation_id', 'user_id', 'side', 'role', 'can_decide', 'last_read_message_id',
            'added_by', 'joined_at', 'removed_at',
        ], Schema::getColumnListing('conversation_participants'));
        $this->assertTrue(Schema::hasColumns('messages', [
            'type', 'visibility', 'client_message_id', 'payload', 'negotiation_offer_version_id',
        ]));

        $this->assertIndexes([
            'conversation_participants' => ['conversation_id,user_id' => true],
            'messages' => [
                'conversation_id,sender_id,client_message_id' => true,
                'conversation_id,visibility,id' => false,
            ],
        ]);

        $this->assertSame([
            'conversation_participants.added_by' => 'SET NULL',
            'conversation_participants.conversation_id' => 'RESTRICT',
            'conversation_participants.user_id' => 'RESTRICT',
            'conversations.purchasing_user_id' => 'RESTRICT',
            'conversations.supplier_user_id' => 'RESTRICT',
            'messages.conversation_id' => 'RESTRICT',
            'messages.negotiation_offer_version_id' => 'RESTRICT',
            'messages.sender_id' => 'RESTRICT',
        ], $this->deleteRules(['conversation_participants', 'conversations', 'messages']));

        // Writers that do not know about channels yet keep working.
        [$conversationId, $purchasing] = $this->conversationFixture();
        $messageId = $this->insertMessage($conversationId, $purchasing->id);
        $message = DB::table('messages')->find($messageId);
        $this->assertSame('text', $message->type);
        $this->assertSame('external', $message->visibility);
    }

    public function test_participant_and_channel_constraints_reject_invalid_rows(): void
    {
        [$conversationId, $purchasing, $supplier] = $this->conversationFixture();
        $outsider = User::factory()->create(['role' => 'purchasing']);

        foreach ([
            'unknown side' => ['side' => 'ADMIN'],
            'lower case side' => ['side' => 'buyer'],
            'unknown role' => ['role' => 'GUEST'],
            'a supplier cannot decide' => ['side' => 'SUPPLIER', 'can_decide' => true],
            'an auditor cannot decide' => ['role' => 'AUDITOR', 'can_decide' => true],
        ] as $case => $overrides) {
            $this->assertRejected(self::CHECK_VIOLATION, fn () => $this->insertParticipant($conversationId, $outsider->id, $overrides), $case);
        }

        $this->insertParticipant($conversationId, $outsider->id, ['role' => 'AUDITOR']);
        $this->assertRejected(self::DUPLICATE_KEY, fn () => $this->insertParticipant($conversationId, $outsider->id), 'one row per member');

        foreach (['Internal', 'secret', ''] as $visibility) {
            $this->assertRejected(
                self::CHECK_VIOLATION,
                fn () => $this->insertMessage($conversationId, $purchasing->id, ['visibility' => $visibility]),
                "visibility '{$visibility}'",
            );
        }

        $clientId = '1b9f2a5e-2f5a-4d0f-9a2e-7f7f3c1a5d10';
        $this->insertMessage($conversationId, $purchasing->id, ['client_message_id' => $clientId, 'visibility' => 'internal']);
        $this->insertMessage($conversationId, $supplier->id, ['client_message_id' => $clientId]);
        $this->insertMessage($conversationId, $purchasing->id);
        $this->insertMessage($conversationId, $purchasing->id);
        $this->assertRejected(
            self::DUPLICATE_KEY,
            fn () => $this->insertMessage($conversationId, $purchasing->id, ['client_message_id' => $clientId]),
            'a resent message is one row',
        );

        $this->assertRejected(self::ROW_IS_REFERENCED, fn () => DB::table('users')->where('id', $supplier->id)->delete(), 'user with messages');
        $this->assertRejected(self::ROW_IS_REFERENCED, fn () => DB::table('conversations')->where('id', $conversationId)->delete(), 'conversation with messages');
        $this->assertSame(4, DB::table('messages')->where('conversation_id', $conversationId)->count());
    }

    public function test_backfill_maps_legacy_pairs_and_keeps_unread_counts(): void
    {
        $this->beginSchemaChange();
        $this->migration(self::CHAT_MIGRATION)->down();

        [$first, $purchasing, $supplier] = $this->conversationFixture();
        [$silent] = $this->conversationFixture($purchasing, $supplier);
        [$gap] = $this->conversationFixture($purchasing, $supplier);
        DB::table('conversations')->where('id', $first)->update(['created_at' => '2026-11-02 03:04:05']);

        $read = ['read_at' => '2026-11-03 00:00:00'];
        $this->insertMessage($first, $supplier->id, $read);
        $lastRead = $this->insertMessage($first, $supplier->id, $read);
        $this->insertMessage($first, $supplier->id);
        $this->insertMessage($first, $purchasing->id);
        // A later message was read while an earlier one was not.
        $beforeGap = $this->insertMessage($gap, $supplier->id, $read);
        $unreadInGap = $this->insertMessage($gap, $supplier->id);
        $this->insertMessage($gap, $supplier->id, $read);

        // More than one 500-row chunk of further conversations.
        $filler = [];
        for ($i = 1; $i <= 1001; $i++) {
            $filler[] = [
                'conversable_type' => 'App\Models\PurchaseRequisition',
                'conversable_id' => 100000 + $i,
                'purchasing_user_id' => $purchasing->id,
                'supplier_user_id' => $supplier->id,
                'status' => 'open',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('conversations')->insert($filler);
        $conversations = DB::table('conversations')->count();

        $before = $this->legacyUnread([$first, $silent], [$purchasing->id, $supplier->id]);

        $this->migration(self::CHAT_MIGRATION)->up();
        $this->migration(self::BACKFILL_MIGRATION)->up();

        $this->assertSame(2 * $conversations, DB::table('conversation_participants')->count());

        $buyer = $this->participant($first, $purchasing->id);
        $this->assertSame(['BUYER', 'OWNER', 1], [$buyer->side, $buyer->role, (int) $buyer->can_decide]);
        $this->assertSame('2026-11-02 03:04:05', $buyer->joined_at);
        $this->assertNull($buyer->added_by);
        $this->assertNull($buyer->removed_at);
        $seller = $this->participant($first, $supplier->id);
        $this->assertSame(['SUPPLIER', 'OWNER', 0], [$seller->side, $seller->role, (int) $seller->can_decide]);

        $this->assertSame($lastRead, (int) $buyer->last_read_message_id);
        $this->assertNull($seller->last_read_message_id);
        $this->assertNull($this->participant($silent, $purchasing->id)->last_read_message_id);
        $this->assertSame($before, $this->pointerUnread([$first, $silent], [$purchasing->id, $supplier->id]));

        // One pointer cannot express a gap, so it stops before the unread message
        // instead of silently marking it as read.
        $this->assertSame($beforeGap, (int) $this->participant($gap, $purchasing->id)->last_read_message_id);
        $this->assertGreaterThan((int) $this->participant($gap, $purchasing->id)->last_read_message_id, $unreadInGap);

        // Safe to run again, and it only ever moves a pointer forward.
        DB::table('messages')->where('id', $unreadInGap)->update($read);
        DB::table('conversation_participants')
            ->where('conversation_id', $first)->where('user_id', $purchasing->id)
            ->update(['last_read_message_id' => $lastRead + 1000]);
        $this->migration(self::BACKFILL_MIGRATION)->up();

        $this->assertSame(2 * $conversations, DB::table('conversation_participants')->count());
        $this->assertSame($unreadInGap + 1, (int) $this->participant($gap, $purchasing->id)->last_read_message_id);
        $this->assertSame($lastRead + 1000, (int) $this->participant($first, $purchasing->id)->last_read_message_id);
        $this->assertSame(0, DB::table('messages')->where('type', '!=', 'text')->orWhere('visibility', '!=', 'external')->count());
    }

    public function test_chat_migration_refuses_to_expose_internal_notes_and_reverses_cleanly(): void
    {
        $this->beginSchemaChange();
        $chat = $this->migration(self::CHAT_MIGRATION);
        [$conversationId, $purchasing] = $this->conversationFixture();
        $noteId = $this->insertMessage($conversationId, $purchasing->id, ['visibility' => 'internal']);

        try {
            $chat->down();
            $this->fail('Dropping the channel column would show internal notes to the supplier.');
        } catch (RuntimeException $exception) {
            $this->assertNotInstanceOf(QueryException::class, $exception);
            $this->assertStringContainsString('internal note', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('messages', 'visibility'));
        $this->assertTrue(Schema::hasTable('conversation_participants'));

        DB::table('messages')->where('id', $noteId)->delete();
        $chat->down();

        $this->assertFalse(Schema::hasTable('conversation_participants'));
        foreach (['type', 'visibility', 'client_message_id', 'payload', 'negotiation_offer_version_id'] as $column) {
            $this->assertFalse(Schema::hasColumn('messages', $column), $column);
        }
        $this->assertSame([
            'conversations.purchasing_user_id' => 'CASCADE',
            'conversations.supplier_user_id' => 'CASCADE',
            'messages.conversation_id' => 'CASCADE',
            'messages.sender_id' => 'CASCADE',
        ], $this->deleteRules(['conversations', 'messages']));

        // A second up() over a finished schema must not fail (partial-failure resume).
        $chat->up();
        $chat->up();
        $this->assertTrue(Schema::hasColumn('messages', 'visibility'));
        $this->assertSame('RESTRICT', $this->deleteRules(['messages'])['messages.sender_id']);
    }

    public function test_admin_cannot_delete_an_account_that_has_chat_history(): void
    {
        [$conversationId, $purchasing, $supplier] = $this->conversationFixture();
        $messageId = $this->insertMessage($conversationId, $supplier->id);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $unused = User::factory()->create(['role' => 'purchasing']);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        foreach (['a sender' => $supplier, 'a silent counterpart' => $purchasing] as $case => $user) {
            $this->from(route('admin.users.index'))
                ->delete(route('admin.users.destroy', $user))
                ->assertRedirect(route('admin.users.index'))
                ->assertSessionHas('error', __('admin.copy.user_has_negotiation_history'));
            $this->assertNotNull(DB::table('users')->find($user->id), $case);
        }
        $this->assertNotNull(DB::table('messages')->find($messageId));

        $this->delete(route('admin.users.destroy', $unused))->assertSessionHas('success');
        $this->assertNull(DB::table('users')->find($unused->id));
    }

    // ─── NEG-18: offer version on the PO pivot ───

    public function test_po_pivot_migration_reverses_reapplies_and_refuses_while_a_po_row_is_linked(): void
    {
        $this->beginSchemaChange();
        $pivot = $this->migration(self::PO_PIVOT_MIGRATION);

        $pivot->down();
        $this->assertFalse(Schema::hasColumn('po_quotations', 'negotiation_offer_version_id'));
        $pivot->up();
        $pivot->up();
        $this->assertTrue(Schema::hasColumn('po_quotations', 'negotiation_offer_version_id'));
        $this->assertTrue(collect(Schema::getForeignKeys('po_quotations'))
            ->contains(fn (array $key): bool => $key['name'] === 'po_quotations_offer_version_foreign'));

        $quotation = $this->quotationFixture();
        $versionId = $this->insertVersion($this->insertThread($quotation));
        $poId = DB::table('purchase_orders')->insertGetId([
            'supplier_id' => $quotation->supplier_id, 'currency' => 'USD', 'po_number' => 'PO/TEST/'.uniqid(),
            'status' => 'active', 'created_by' => $quotation->supplier_id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('po_quotations')->insert(['po_id' => $poId, 'quotation_id' => $quotation->id, 'negotiation_offer_version_id' => $versionId, 'created_at' => now(), 'updated_at' => now()]);

        try {
            $pivot->down();
            $this->fail('Rollback must refuse while a PO row is linked to an offer version.');
        } catch (RuntimeException $exception) {
            $this->assertNotInstanceOf(QueryException::class, $exception);
            $this->assertStringContainsString('linked to an offer version', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('po_quotations', 'negotiation_offer_version_id'));
        $this->assertRejected(self::ROW_IS_REFERENCED, fn () => DB::table('negotiation_offer_versions')->where('id', $versionId)->delete(), 'FK RESTRICT');
    }

    // ─── Helpers ───

    /** Leave the data-test transaction and make the next test rebuild the schema. */
    private function beginSchemaChange(): void
    {
        DB::rollBack();
        self::$schemaReady = false;
    }

    private function migration(string $path): Migration
    {
        return require database_path($path);
    }

    private function assertCoreRollbackRefused(): void
    {
        try {
            $this->migration(self::CORE_MIGRATION)->down();
            $this->fail('Rollback must refuse while negotiation evidence exists.');
        } catch (RuntimeException $exception) {
            // QueryException extends RuntimeException: require the guard's own message.
            $this->assertNotInstanceOf(QueryException::class, $exception);
            $this->assertStringContainsString('negotiation evidence', $exception->getMessage());
        }

        foreach (self::CORE_TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    /** @param  list<int>  $driverCodes */
    private function assertRejected(array $driverCodes, Closure $write, string $case): void
    {
        try {
            $write();
        } catch (QueryException $exception) {
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $driverCodes, $case.': '.$exception->getMessage());

            return;
        }

        $this->fail("Database accepted a row it must reject: {$case}");
    }

    /** @param  array<string, array<string, bool>>  $expected table => [columns => unique] */
    private function assertIndexes(array $expected): void
    {
        foreach ($expected as $table => $indexes) {
            $actual = [];
            foreach (Schema::getIndexes($table) as $index) {
                $this->assertLessThanOrEqual(64, strlen($index['name']));
                $columns = implode(',', $index['columns']);
                $actual[$columns] = ($actual[$columns] ?? false) || $index['unique'];
            }

            foreach ($indexes as $columns => $unique) {
                $this->assertArrayHasKey($columns, $actual, "{$table}: {$columns}");
                $this->assertSame($unique, $actual[$columns], "{$table}: {$columns}");
            }
        }
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, string> "table.column" => delete rule, ordered by key
     */
    private function deleteRules(array $tables): array
    {
        $rules = [];

        foreach ($tables as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                $rules[$table.'.'.implode(',', $key['columns'])] = strtoupper($key['on_delete']);
            }
        }

        ksort($rules);

        return $rules;
    }

    /** @return array{0: int, 1: User, 2: User} conversation id, purchasing user, supplier */
    private function conversationFixture(?User $purchasing = null, ?User $supplier = null): array
    {
        $quotation = $this->quotationFixture();
        $purchasing ??= $this->purchasing;
        $supplier ??= $this->supplier;

        $conversationId = DB::table('conversations')->insertGetId([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $quotation->pr_id,
            'purchasing_user_id' => $purchasing->id,
            'supplier_user_id' => $supplier->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$conversationId, $purchasing, $supplier];
    }

    /** @param  array<string, mixed>  $overrides */
    private function insertMessage(int $conversationId, int $senderId, array $overrides = []): int
    {
        return DB::table('messages')->insertGetId(array_merge([
            'conversation_id' => $conversationId,
            'sender_id' => $senderId,
            'body' => 'Fixture message',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    /** @param  array<string, mixed>  $overrides */
    private function insertParticipant(int $conversationId, int $userId, array $overrides = []): void
    {
        DB::table('conversation_participants')->insert(array_merge([
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'side' => 'BUYER',
            'role' => 'COLLABORATOR',
            'can_decide' => false,
            'joined_at' => now(),
        ], $overrides));
    }

    private function participant(int $conversationId, int $userId): object
    {
        return DB::table('conversation_participants')
            ->where('conversation_id', $conversationId)->where('user_id', $userId)->sole();
    }

    /**
     * @param  list<int>  $conversationIds
     * @param  list<int>  $userIds
     * @return array<string, int>
     */
    private function legacyUnread(array $conversationIds, array $userIds): array
    {
        $counts = [];
        foreach ($conversationIds as $conversationId) {
            foreach ($userIds as $userId) {
                $counts[$conversationId.':'.$userId] = DB::table('messages')
                    ->where('conversation_id', $conversationId)->where('sender_id', '!=', $userId)
                    ->whereNull('read_at')->count();
            }
        }

        return $counts;
    }

    /**
     * @param  list<int>  $conversationIds
     * @param  list<int>  $userIds
     * @return array<string, int>
     */
    private function pointerUnread(array $conversationIds, array $userIds): array
    {
        $counts = [];
        foreach ($conversationIds as $conversationId) {
            foreach ($userIds as $userId) {
                $counts[$conversationId.':'.$userId] = DB::table('messages')
                    ->where('conversation_id', $conversationId)->where('sender_id', '!=', $userId)
                    ->where('id', '>', (int) $this->participant($conversationId, $userId)->last_read_message_id)
                    ->count();
            }
        }

        return $counts;
    }

    private function quotationFixture(): Quotation
    {
        if (! $this->hasActors) {
            $this->setUpProcurementActors();
            $this->hasActors = true;
        }

        return $this->createQuotation($this->createRequisition());
    }

    /** @param  array<string, mixed>  $overrides */
    private function insertThread(Quotation $quotation, array $overrides = []): int
    {
        return DB::table('negotiation_threads')->insertGetId(array_merge([
            'quotation_id' => $quotation->id,
            'pr_id' => $quotation->pr_id,
            'supplier_id' => $quotation->supplier_id,
            'status' => 'SUBMITTED',
            'turn' => 'BUYER',
            'current_offer_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    /** @param  array<string, mixed>  $overrides */
    private function insertVersion(int $threadId, array $overrides = []): int
    {
        return DB::table('negotiation_offer_versions')->insertGetId(array_merge([
            'negotiation_thread_id' => $threadId,
            'offer_version' => 1,
            'party' => 'SUPPLIER',
            'kind' => 'offer',
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'rate_to_idr' => '16000.0000',
            'total_amount' => '75.0000',
            'total_amount_idr' => '1200000.0000',
            'content_hash' => str_repeat('a', 64),
            'created_by' => $this->supplier->id,
            'created_by_name' => $this->supplier->name,
            'created_at' => now(),
        ], $overrides));
    }

    private function insertLine(int $versionId, int $prItemId): void
    {
        DB::table('negotiation_offer_version_lines')->insert([
            'negotiation_offer_version_id' => $versionId,
            'pr_item_id' => $prItemId,
            'material_name' => 'Mission 01 Material 1',
            'shape' => 'Flat',
            'requested_qty' => 10,
            'is_available' => true,
            'qty' => 10,
            'price_per_kg' => '2.5000',
            'weight_per_unit' => '3.0000',
            'total_weight_kg' => '30.0000',
            'amount' => '75.0000',
            'dimensions' => json_encode(['thickness' => '2.0000']),
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function insertAudit(int $threadId, array $overrides = []): void
    {
        DB::table('negotiation_audit_events')->insert(array_merge([
            'negotiation_thread_id' => $threadId,
            'seq' => 1,
            'event' => 'offer_submitted',
            'offer_version' => 1,
            'actor_id' => null,
            'actor_side' => 'SUPPLIER',
            'payload' => json_encode(['offer_version' => 1]),
            'event_hash' => str_repeat('b', 64),
            'hash_key_id' => 'test',
            'occurred_at' => now(),
        ], $overrides));
    }
}
