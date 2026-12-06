<?php

namespace App\Console\Commands;

use App\Events\AuthSecurityEvent;
use App\Models\User;
use App\Services\Auth\SessionRevocationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Reset legacy non-Argon2id dummy account passwords to "password" for dummy/staging cPanel runs.
 * Idempotent by default: skips accounts already hashed with Argon2id unless --all is specified.
 */
class ResetLegacyDummyPasswordsCommand extends Command
{
    protected $signature = 'auth:reset-legacy-dummy-passwords
                            {--all : Reset all users instead of only non-Argon2id hashes}
                            {--force : Allow execution in non-local/non-testing staging environments}';

    protected $description = 'Set dummy passwords to "password" using Argon2id (defaults to legacy non-Argon2id hashes only)';

    public function handle(SessionRevocationService $revocation): int
    {
        if (app()->isProduction()) {
            $this->error('Command ini dinonaktifkan di environment production.');

            return self::FAILURE;
        }

        if (! app()->environment(['local', 'testing']) && ! $this->option('force')) {
            $this->error('Command ini butuh --force saat dijalankan di luar environment local/testing.');

            return self::FAILURE;
        }

        $resetAll = (bool) $this->option('all');
        $updated = 0;
        $hasher = Hash::driver('argon2id');
        /** @var list<User> $resetUsers */
        $resetUsers = [];

        DB::transaction(function () use ($resetAll, $hasher, $revocation, &$updated, &$resetUsers): void {
            $query = User::query()->select(['id', 'email', 'password', 'auth_session_version', 'remember_token']);

            if (! $resetAll) {
                $query->where(function ($builder): void {
                    $builder->whereNull('password')
                        ->orWhere('password', 'not like', '$argon2id$%');
                });
            }

            $query->chunkById(100, function ($users) use ($hasher, $revocation, &$updated, &$resetUsers): void {
                foreach ($users as $user) {
                    $user->forceFill([
                        'password' => $hasher->make('password'),
                    ])->saveQuietly();
                    $revocation->revokeOtherSessions($user);
                    $resetUsers[] = $user;
                    $updated++;
                }
            });
        });

        foreach ($resetUsers as $user) {
            event(new AuthSecurityEvent('password_changed', $user, metadata: [
                'reason' => 'legacy_dummy_password_reset',
            ]));
        }

        $this->info("Updated {$updated} user(s) to Argon2id default password.");

        return self::SUCCESS;
    }
}
