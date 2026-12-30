<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\KnownDeviceService;
use App\Services\Auth\SessionInventoryService;
use App\Support\Auth\SessionLifecycle;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;

/**
 * Extends Laravel's StartSession so read-only background polls and passive
 * session status checks never slide the database session `last_activity`
 * timestamp or refresh the session cookie expiration, and non-HTML JSON/204
 * responses preserve unconsumed redirect flash data for the next page render.
 */
class StartPortalSession extends StartSession
{
    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        $request->setLaravelSession(
            $this->startSession($request, $session)
        );

        $initialId = $session->getId();
        $initialAttributes = $session->all();

        $this->collectGarbage($session);

        $response = $next($request);

        if (SessionLifecycle::shouldSkipSessionTouch($request)
            && $session->getId() === $initialId
            && $session->all() === $initialAttributes) {
            return $response;
        }

        $this->storeCurrentUrl($request, $session);

        $this->addCookieToResponse($response, $session);

        // Limit both explicit redirects and Laravel validation redirects. Never
        // filter pending flash carried over from a different form by a JSON poll.
        if (in_array('_old_input', (array) $session->get('_flash.new', []), true)) {
            $this->limitAuthenticationInput($request);
        }

        if ($this->shouldPreservePendingFlash($response, $session, $initialId)) {
            $remainingOldFlash = array_values(array_filter(
                (array) $session->get('_flash.old', []),
                static fn (mixed $key): bool => is_string($key) && $session->exists($key),
            ));

            if ($remainingOldFlash !== []) {
                $session->keep($remainingOldFlash);
            }
        }

        $this->saveSession($request);

        if (config('session.driver') === 'database' && $session->getId() !== '') {
            $user = $request->user();
            if ($user instanceof User) {
                $deviceHash = app(KnownDeviceService::class)->currentDeviceHash($request);
                if ($deviceHash !== null) {
                    app(SessionInventoryService::class)->bindDeviceHash(
                        $session->getId(),
                        (int) $user->getKey(),
                        $deviceHash,
                    );
                }
            }
        }

        return $response;
    }

    private function limitAuthenticationInput(Request $request): void
    {
        $fields = match ($request->route()?->getName()) {
            'login.store' => ['email' => 255],
            'supplier.registration.access.credentials' => ['email' => 255],
            'supplier.registration.access' => ['reference' => 50],
            'two-factor.challenge.store', 'password.confirm.store', 'password.update',
            'profile.logout-other-devices', 'profile.two-factor.start', 'profile.two-factor.confirm',
            'profile.two-factor.recovery-codes', 'profile.two-factor.destroy' => [],
            default => null,
        };
        if ($fields === null) {
            return;
        }

        $session = $request->session();
        $input = $session->get('_old_input', []);
        $safe = [];
        foreach ($fields as $key => $maxLength) {
            $value = $input[$key] ?? null;
            if (is_string($value) && mb_strlen($value) <= $maxLength) {
                $safe[$key] = $value;
            }
        }
        if ($request->routeIs('login.store') && in_array($input['remember'] ?? null, [true, 1, '1'], true)) {
            $safe['remember'] = '1';
        }

        $session->put('_old_input', $safe);
    }

    private function shouldPreservePendingFlash(mixed $response, mixed $session, string $initialId): bool
    {
        if (! $response instanceof Response) {
            return false;
        }

        if (! ($response instanceof JsonResponse || $response->getStatusCode() === 204)) {
            return false;
        }

        if ($session->getId() !== $initialId) {
            return false;
        }

        if ((array) $session->get('_flash.new', []) !== []) {
            return false;
        }

        return (array) $session->get('_flash.old', []) !== [];
    }
}
