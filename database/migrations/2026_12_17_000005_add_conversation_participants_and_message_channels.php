<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Participants, message type and channel (plan section 5.2), and restrict
 * instead of cascade on the chat foreign keys so that deleting a user or a
 * conversation can no longer delete negotiation evidence (CT-05).
 *
 * Every step checks what already exists, so a run that stopped halfway (MySQL
 * DDL is not transactional) can simply be repeated. Existing rows are not
 * rewritten: the new columns come with defaults.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string, 2: string}> table, column, referenced table */
    private const CHAT_FOREIGN_KEYS = [
        ['conversations', 'purchasing_user_id', 'users'],
        ['conversations', 'supplier_user_id', 'users'],
        ['messages', 'conversation_id', 'conversations'],
        ['messages', 'sender_id', 'users'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('conversation_participants')) {
            Schema::create('conversation_participants', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('conversation_id')->constrained('conversations')->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->string('side', 10);
                $table->string('role', 16);
                $table->boolean('can_decide')->default(false);
                // No foreign key: a read position, not a reference that must hold a row.
                $table->unsignedBigInteger('last_read_message_id')->nullable();
                $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('joined_at')->useCurrent();
                $table->timestamp('removed_at')->nullable();

                $table->unique(['conversation_id', 'user_id'], 'conv_participants_member_unique');
            });
        }

        $this->addCheck('conversation_participants', 'conv_participants_side_chk', "CAST(side AS BINARY) IN ('BUYER', 'SUPPLIER')");
        $this->addCheck('conversation_participants', 'conv_participants_role_chk', "CAST(role AS BINARY) IN ('OWNER', 'COLLABORATOR', 'APPROVER', 'AUDITOR')");
        $this->addCheck('conversation_participants', 'conv_participants_decide_chk', "can_decide = 0 OR (CAST(side AS BINARY) <> 'SUPPLIER' AND CAST(role AS BINARY) <> 'AUDITOR')");

        $columns = [
            'type' => fn (Blueprint $table) => $table->string('type', 24)->default('text'),
            'visibility' => fn (Blueprint $table) => $table->string('visibility', 10)->default('external'),
            'client_message_id' => fn (Blueprint $table) => $table->char('client_message_id', 36)->nullable(),
            'payload' => fn (Blueprint $table) => $table->json('payload')->nullable(),
            'negotiation_offer_version_id' => fn (Blueprint $table) => $table->unsignedBigInteger('negotiation_offer_version_id')->nullable(),
        ];

        foreach ($columns as $column => $definition) {
            if (! Schema::hasColumn('messages', $column)) {
                Schema::table('messages', function (Blueprint $table) use ($definition): void {
                    $definition($table);
                });
            }
        }

        $this->addCheck('messages', 'messages_visibility_chk', "CAST(visibility AS BINARY) IN ('external', 'internal')");

        if (! Schema::hasIndex('messages', 'messages_client_id_unique')) {
            Schema::table('messages', function (Blueprint $table): void {
                $table->unique(['conversation_id', 'sender_id', 'client_message_id'], 'messages_client_id_unique');
            });
        }

        if (! Schema::hasIndex('messages', 'messages_channel_idx')) {
            Schema::table('messages', function (Blueprint $table): void {
                $table->index(['conversation_id', 'visibility', 'id'], 'messages_channel_idx');
            });
        }

        if ($this->foreignKey('messages', 'negotiation_offer_version_id') === null) {
            Schema::table('messages', function (Blueprint $table): void {
                $table->foreign('negotiation_offer_version_id', 'messages_offer_version_foreign')
                    ->references('id')->on('negotiation_offer_versions')->restrictOnDelete();
            });
        }

        $this->setChatDeleteRule('restrict');
    }

    public function down(): void
    {
        // Checked before the first DDL statement. Without the channel column the
        // previous code would show internal notes to the supplier.
        if (Schema::hasColumn('messages', 'visibility')) {
            $internal = DB::table('messages')->where('visibility', 'internal')->count();
            $linked = Schema::hasColumn('messages', 'negotiation_offer_version_id')
                ? DB::table('messages')->whereNotNull('negotiation_offer_version_id')->count()
                : 0;

            if ($internal > 0 || $linked > 0) {
                throw new RuntimeException("Cannot roll back message channels: {$internal} internal note(s) and {$linked} offer message(s) exist.");
            }
        }

        $this->setChatDeleteRule('cascade');

        if ($this->foreignKey('messages', 'negotiation_offer_version_id') !== null) {
            Schema::table('messages', function (Blueprint $table): void {
                $table->dropForeign('messages_offer_version_foreign');
            });
        }

        $this->dropCheck('messages', 'messages_visibility_chk');

        foreach (['messages_client_id_unique' => 'dropUnique', 'messages_channel_idx' => 'dropIndex'] as $index => $method) {
            if (Schema::hasIndex('messages', $index)) {
                Schema::table('messages', function (Blueprint $table) use ($index, $method): void {
                    $table->{$method}($index);
                });
            }
        }

        foreach (['negotiation_offer_version_id', 'payload', 'client_message_id', 'visibility', 'type'] as $column) {
            if (Schema::hasColumn('messages', $column)) {
                Schema::table('messages', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }

        Schema::dropIfExists('conversation_participants');
    }

    private function setChatDeleteRule(string $rule): void
    {
        foreach (self::CHAT_FOREIGN_KEYS as [$tableName, $column, $referenced]) {
            $current = $this->foreignKey($tableName, $column);

            if ($current !== null && strtolower($current['on_delete']) === $rule) {
                continue;
            }

            if ($current !== null) {
                Schema::table($tableName, function (Blueprint $table) use ($current): void {
                    $table->dropForeign($current['name']);
                });
            }

            Schema::table($tableName, function (Blueprint $table) use ($column, $referenced, $rule): void {
                $table->foreign($column)->references('id')->on($referenced)->onDelete($rule);
            });
        }
    }

    /** @return array{name: string, on_delete: string}|null */
    private function foreignKey(string $table, string $column): ?array
    {
        foreach (Schema::getForeignKeys($table) as $key) {
            if ($key['columns'] === [$column]) {
                return $key;
            }
        }

        return null;
    }

    private function addCheck(string $table, string $name, string $expression): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! $this->hasConstraint($table, $name)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }

    private function dropCheck(string $table, string $name): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && $this->hasConstraint($table, $name)) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
        }
    }

    private function hasConstraint(string $table, string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->exists();
    }
};
