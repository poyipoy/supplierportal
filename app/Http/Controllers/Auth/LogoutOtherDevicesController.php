<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\SessionRevocationService;
use App\Support\Auth\PasswordHashVerifier;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class LogoutOtherDevicesController extends Controller
{
    public function __invoke(Request $request, SessionRevocationService $revocation): RedirectResponse
    {
        $validated = $request->validateWithBag('logoutOtherDevices', [
            'password' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                    $user = $request->user();
                    if (! $user instanceof User || ! is_string($value) || ! PasswordHashVerifier::check($value, (string) $user->getAuthPassword())) {
                        $fail(__('validation.current_password'));
                    }
                },
            ],
        ]);

        $user = $request->user();
        if ($user instanceof User && PasswordHashVerifier::isLegacyBcryptHash((string) $user->getAuthPassword())) {
            $user->forceFill(['password' => Hash::make($validated['password'])])->saveQuietly();
        }

        Auth::logoutOtherDevices($validated['password']);
        $revocation->revokeOtherSessions($request->user(), $request, true);

        return back()->with('status', 'other-devices-logged-out');
    }
}
