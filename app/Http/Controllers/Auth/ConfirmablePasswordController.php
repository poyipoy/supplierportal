<?php

namespace App\Http\Controllers\Auth;

use App\Events\AuthSecurityEvent;
use App\Http\Controllers\Controller;
use App\Services\Auth\PasswordConfirmationContinuationService;
use App\Services\Auth\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ConfirmablePasswordController extends Controller
{
    /**
     * Show the confirm password view.
     */
    public function show(): View
    {
        return view('auth.confirm-password');
    }

    /**
     * Confirm the user's password.
     */
    public function store(Request $request, PasswordConfirmationContinuationService $continuation): View|RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'string', 'max:255'],
        ]);

        if (! Auth::guard('web')->validate([
            'email' => $request->user()->email,
            'password' => $request->password,
        ])) {
            event(new AuthSecurityEvent('password_confirmation_failed', $request->user()));

            throw ValidationException::withMessages([
                'password' => __('auth.confirmation.incorrect'),
            ]);
        }

        $request->session()->put('auth.password_confirmed_at', Date::now()->unix());

        $pendingAction = $continuation->pull($request);

        // Halaman yang diminta sebelum konfirmasi (mis. form edit) dibuka kembali,
        // dengan pemeriksaan origin kedua agar tidak menjadi open redirect.
        if ($pendingAction !== null && $pendingAction['method'] === 'GET') {
            return redirect()->to(TwoFactorService::safeIntendedUrl(
                $request,
                $pendingAction['url'],
                route('profile.edit', absolute: false),
            ));
        }

        if ($pendingAction !== null) {
            return view('auth.password-confirmation-continuation', [
                'action' => $pendingAction,
            ]);
        }

        return redirect()->route('profile.edit');
    }
}
