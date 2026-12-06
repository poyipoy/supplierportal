<?php

namespace App\Auth;

use App\Services\Auth\RememberTokenService;
use App\Support\Auth\PasswordHashVerifier;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

class DeviceAwareUserProvider extends EloquentUserProvider
{
    public function validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool
    {
        $plain = $credentials['password'] ?? null;

        if (! is_string($plain) || $plain === '') {
            return false;
        }

        return PasswordHashVerifier::check($plain, (string) $user->getAuthPassword());
    }

    public function retrieveByToken($identifier, #[SensitiveParameter] $token): ?Authenticatable
    {
        $rememberTokens = app(RememberTokenService::class);
        $matchedUser = $rememberTokens->resolveUserByToken($identifier, (string) $token);

        if ($matchedUser !== null) {
            return $matchedUser;
        }

        return null;
    }
}
