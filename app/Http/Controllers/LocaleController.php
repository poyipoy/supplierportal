<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Geo\RegistrationGeoGate;
use App\Services\QuickAccessService;
use App\Services\UserPreferenceService;
use App\Support\JsTranslations;
use App\Support\PortalContext;
use App\Support\PortalPath;
use App\Support\Ui\ShellChrome;
use App\Support\WorkspaceShell;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LocaleController extends Controller
{
    /**
     * Switch the application locale between 'en' and 'id'.
     */
    public function switch(Request $request, UserPreferenceService $preferences, RegistrationGeoGate $geoGate, string $locale = ''): Response
    {
        $targetLocale = $locale !== '' ? $locale : $request->input('locale');
        $validLocale = UserPreferenceService::normalizeLocale($targetLocale);
        $user = $request->user();
        $preview = $request->attributes->get('locale.preview') === true && $request->expectsJson();
        if ($preview) {
            $validLocale = app()->getLocale();
        } elseif ($user instanceof User) {
            $validLocale = $request->isMethod('post')
                ? $preferences->saveLocale($user, $validLocale)['locale']
                : $preferences->for($user)['locale'];
        }

        if (! $preview) {
            $request->session()->put('locale', $validLocale);
        }
        app()->setLocale($validLocale);

        if ($request->expectsJson()) {
            if ($request->isMethod('post') && $request->boolean('persist_only')) {
                return response()->json(['status' => 'success', 'locale' => $validLocale])
                    ->header('Cache-Control', 'no-store, private');
            }

            $payload = [
                'status' => 'success',
                'locale' => $validLocale,
                'pagination_label' => __('pagination.navigation'),
                'i18n' => JsTranslations::payload(),
                'datatables' => __('datatables'),
                'session_copy' => [
                    'restored' => __('security.session_reconnect.restored'),
                    'failed' => __('security.session_reconnect.failed'),
                ],
            ];

            if (
                ($request->isMethod('post') || $preview)
                && $user instanceof User
                && $request->boolean('include_shell')
                && WorkspaceShell::enabled()
            ) {
                $shellPayload = $this->buildShellChromePayload($request, $user, $preferences);
                $payload['shell_html'] = $shellPayload['shell_html'];
                $payload['workspace_config'] = $shellPayload['workspace_config'];
            }

            return response()
                ->json($payload)
                ->header('Cache-Control', 'no-store, private');
        }

        $returnTo = $this->safeReturnPath($request->input('return_to'));
        if ($returnTo !== null) {
            $strippedReturn = $this->safeReturnPath(PortalPath::stripBaseUrl($returnTo, $request));
            if ($strippedReturn !== null) {
                if (! ($user instanceof User) && $this->isPublicRegistrationPath($strippedReturn) && ! $geoGate->allowsRequest($request)) {
                    return redirect()->route('login');
                }

                return redirect()->to($strippedReturn);
            }
        }

        return $user instanceof User
            ? redirect()->to(PortalContext::dashboard($user))
            : ($geoGate->allowsRequest($request)
                ? redirect()->route('supplier.register')
                : redirect()->route('login'));
    }

    /**
     * Build lightweight, script-free server-rendered shell chrome and localized config for
     * single-round-trip Workspace Shell locale switching. Strictly derived from authenticated user.
     *
     * @return array{shell_html: string, workspace_config: array<string, mixed>}
     */
    private function buildShellChromePayload(Request $request, User $user, UserPreferenceService $preferences): array
    {
        $workspaceConfig = WorkspaceShell::localeShellConfig($user, $request);
        $userPrefs = $preferences->for($user);
        $quickAccess = app(QuickAccessService::class);
        $quickAccessItems = $quickAccess->selectedFor(
            $user,
            $userPrefs['quick_access'] ?? [],
            $quickAccess->contextFor($user),
        );
        $dashboardUrl = PortalContext::dashboard($user, absolute: true);

        $rendered = view('partials.locale-shell-chrome', [
            'isWorkspaceShell' => true,
            'initialMode' => 'shortcuts',
            'isShortcutsInitial' => true,
            'initNotifCount' => 0,
            'initChatCount' => 0,
            'dashboardUrl' => $dashboardUrl,
            'quickAccessItems' => $quickAccessItems,
            'workspaceConfig' => $workspaceConfig,
            'shellChromePayload' => ShellChrome::enabled() ? ShellChrome::payloadFor($user, $request, $userPrefs) : null,
        ])->render();

        // morphDomTree ignores <script> and <style>; stripping them cuts payload size by ~75%.
        $stripped = preg_replace('/<(script|style)\b[^>]*>[\s\S]*?<\/\1>/i', '', $rendered);

        return [
            'shell_html' => is_string($stripped) ? $stripped : $rendered,
            'workspace_config' => $workspaceConfig,
        ];
    }

    private function safeReturnPath(mixed $returnTo): ?string
    {
        if (! is_string($returnTo) || strlen($returnTo) > 4096 || ! str_starts_with($returnTo, '/') || str_starts_with($returnTo, '//')) {
            return null;
        }

        $decoded = $returnTo;
        for ($index = 0; $index < 6; $index++) {
            $next = rawurldecode($decoded);
            if (preg_match('/[\x00-\x1F\x7F\\\\]/', $next) === 1) {
                return null;
            }
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }

        // Reject excessively nested percent-encoding that still did not stabilize.
        if (rawurldecode($decoded) !== $decoded) {
            return null;
        }

        if (str_starts_with($decoded, '//')) {
            return null;
        }

        $originalParts = parse_url($returnTo);
        $decodedParts = parse_url($decoded);
        if (! is_array($originalParts)
            || ! is_array($decodedParts)
            || isset($originalParts['scheme'])
            || isset($originalParts['host'])
            || isset($originalParts['user'])
            || isset($originalParts['pass'])
            || isset($decodedParts['scheme'])
            || isset($decodedParts['host'])
            || isset($decodedParts['user'])
            || isset($decodedParts['pass'])) {
            return null;
        }

        return $returnTo;
    }

    private function isPublicRegistrationPath(string $path): bool
    {
        $pathOnly = (string) (parse_url($path, PHP_URL_PATH) ?? '');
        $normalized = strtolower(PortalPath::strip($pathOnly));

        return $normalized === '/supplier/register'
            || str_starts_with($normalized, '/supplier/register/')
            || $normalized === '/supplier/registration'
            || str_starts_with($normalized, '/supplier/registration/');
    }
}
