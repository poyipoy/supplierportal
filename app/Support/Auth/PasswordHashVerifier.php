<?php

namespace App\Support\Auth;

use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

final class PasswordHashVerifier
{
    public static function isLegacyBcryptHash(string $hash): bool
    {
        return preg_match('/^\$2[aby]\$(?:0[4-9]|[12]\d|3[01])\$/', $hash) === 1;
    }

    /**
     * Verify Argon2id passwords via the default driver while allowing legacy $2a$/$2b$/$2y$
     * bcrypt hashes without raising a RuntimeException under strict Argon verification.
     * Weak or unknown hash formats (e.g. $1$ MD5-crypt) still fail closed via Hash::check().
     */
    public static function check(#[SensitiveParameter] string $plainPassword, string $targetHash): bool
    {
        if (self::isLegacyBcryptHash($targetHash)) {
            return Hash::driver('bcrypt')->check($plainPassword, $targetHash);
        }

        return Hash::check($plainPassword, $targetHash);
    }
}
