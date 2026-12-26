<?php

namespace App\Http\Controllers\Auth;

use App\Events\AuthSecurityEvent;
use App\Http\Controllers\Controller;
use App\Services\Auth\CompleteLoginService;
use App\Services\Auth\RememberTokenService;
use App\Services\Auth\SessionReconnectService;
use App\Services\Auth\Sso\SsoTransactionStore;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

class SsoCallbackController extends Controller
{
    public function __invoke(Request $request, SsoTransactionStore $transactions): RedirectResponse
    {
        abort_unless(config('sso.enabled'), 404);
        $request->session()->forget(['sso.verified_at', 'sso.client_id']);
        $transaction = $transactions->pull($request, $request->query('state'));

        if ($transaction === null) {
            return $this->restart($request, 'invalid_state');
        }
        $intendedUserId = isset($transaction['intended_user_id']) && is_numeric($transaction['intended_user_id'])
            ? (int) $transaction['intended_user_id']
            : null;
        $request->session()->put('sso.intended', $transactions->safeIntendedUrl($request, $transaction['intended']));
        if ($intendedUserId !== null) {
            $request->session()->put(CompleteLoginService::SSO_INTENDED_USER_ID_KEY, $intendedUserId);
        } else {
            $request->session()->forget(CompleteLoginService::SSO_INTENDED_USER_ID_KEY);
        }

        if ($request->query->has('error')) {
            return $this->restart($request, 'authorization_denied', __('auth.sso.access_denied'));
        }
        $code = $request->query('code');
        if (! $request->user()->isAuthenticationEligible()
            || ! is_string($code) || $code === '' || strlen($code) > 8192
            || $transaction['client_id'] !== (string) config('sso.client_id')
            || $transaction['redirect_uri'] !== route('sso.callback')) {
            return $this->restart($request, 'invalid_callback');
        }

        try {
            // Issuance, identity checks and revocation share the portal database.
            // On failure a rollback prevents a newly minted active token surviving.
            $matches = DB::transaction(function () use ($request, $transaction, $code): bool {
                $exchange = app(ServerRequestInterface::class)
                    ->withMethod('POST')
                    ->withQueryParams([])
                    ->withParsedBody([
                        'grant_type' => 'authorization_code',
                        'client_id' => $transaction['client_id'],
                        'redirect_uri' => $transaction['redirect_uri'],
                        'code' => $code,
                        'code_verifier' => $transaction['verifier'],
                    ]);
                $response = app(AuthorizationServer::class)->respondToAccessTokenRequest($exchange, app(ResponseInterface::class));
                $payload = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
                if (! is_string($payload['access_token'] ?? null)) {
                    throw new RuntimeException('SSO exchange did not issue a token.');
                }

                $publicKey = str_replace('\\n', "\n", config('passport.public_key') ?? '');
                $claims = JWT::decode($payload['access_token'], new Key($publicKey ?: 'file://'.Passport::keyPath('oauth-public.key'), 'RS256'));
                $tokenId = $claims->jti ?? null;
                if (! is_string($tokenId) || ! is_numeric($claims->exp ?? null)
                    || $claims->exp <= now()->timestamp) { // biz-time:ignore JWT expiry is an instant
                    throw new RuntimeException('SSO token claims are invalid.');
                }
                $token = Passport::token()->newQuery()->whereKey($tokenId)->lockForUpdate()->firstOrFail();
                if ((string) $token->client_id !== $transaction['client_id'] || $token->revoked) {
                    throw new RuntimeException('SSO token binding is invalid.');
                }
                $audience = is_array($claims->aud ?? null) ? $claims->aud : [$claims->aud ?? null];
                $matches = (string) ($claims->sub ?? '') === (string) $request->user()->getAuthIdentifier()
                    && (string) $token->user_id === (string) $request->user()->getAuthIdentifier()
                    && $audience === [$transaction['client_id']];

                // Use the installed Passport bridge repositories (13.x public repositories changed).
                foreach (Passport::refreshToken()->newQuery()->where('access_token_id', $tokenId)->pluck('id') as $refreshId) {
                    app(RefreshTokenRepository::class)->revokeRefreshToken($refreshId);
                }
                app(AccessTokenRepository::class)->revokeAccessToken($tokenId);

                return $matches;
            });
        } catch (Throwable) {
            // Do not report exception messages/objects: they can carry codes and tokens.
            return $this->restart($request, 'exchange_failed');
        }

        if (! $matches) {
            $mismatchUser = $request->user();
            $sessionId = $request->hasSession() ? $request->session()->getId() : '';
            $reconnect = app(SessionReconnectService::class);
            $rememberTokens = app(RememberTokenService::class);

            if ($sessionId !== '') {
                $reconnect->markSessionRevoked($sessionId, 'sso_subject_mismatch');
            }
            $reconnect->revokeGrantFromCookie($request, 'sso_subject_mismatch');

            if ($mismatchUser !== null) {
                $reconnect->revokeOtherGrants($mismatchUser, null, 'sso_subject_mismatch');
                $rememberTokens->revokeCurrentRecallerCookie($request, $mismatchUser);
                $rememberTokens->revokeOtherTokens($mismatchUser, null);
            }

            event(new AuthSecurityEvent('sso_subject_mismatch', $mismatchUser, metadata: ['client_id' => (string) config('sso.client_id'), 'reason' => 'identity_mismatch']));
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('status', __('auth.feedback.sso_restart'));
        }

        $request->session()->put([
            'sso.verified_at' => now()->timestamp, // biz-time:ignore session verification is an instant
            'sso.client_id' => $transaction['client_id'],
        ]);
        app(SessionReconnectService::class)->markGrantSsoAuthenticated($request, $request->user());
        $request->session()->forget(['sso.intended', CompleteLoginService::SSO_INTENDED_USER_ID_KEY]);
        event(new AuthSecurityEvent('sso_authorization_completed', $request->user(), metadata: ['client_id' => $transaction['client_id']]));

        $safeIntended = $transactions->safeIntendedUrl($request, $transaction['intended']);
        $destination = app(CompleteLoginService::class)->resolvePostLoginDestination(
            $request,
            $request->user(),
            $safeIntended,
            $intendedUserId,
        );

        return redirect()->to($destination);
    }

    private function restart(Request $request, string $reason, ?string $message = null): RedirectResponse
    {
        event(new AuthSecurityEvent('sso_state_rejected', $request->user(), metadata: ['client_id' => (string) config('sso.client_id'), 'reason' => $reason]));

        return redirect()->route('login')->with('status', $message ?? __('auth.feedback.sso_restart'));
    }
}
