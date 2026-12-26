<?php

namespace App\Services\Geo;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Single decision point for public supplier registration & tracking country geofencing.
 */
final class RegistrationGeoGate
{
    private const REQUEST_ATTRIBUTE = '_registration_geo_allowed';

    private const WARNING_COOLDOWN_SECONDS = 3600;

    /** @var array<string, int> In-process fallback cooldown when the cache store is unavailable. */
    private static array $processWarningTimestamps = [];

    public function __construct(
        private readonly RirCountryDatabase $database,
    ) {}

    /**
     * Evaluate whether the incoming HTTP request is allowed to see/use public registration & tracking.
     * Memoized per Request so multiple callers in one request execute at most one disk lookup.
     */
    public function allowsRequest(Request $request): bool
    {
        if ($request->attributes->has(self::REQUEST_ATTRIBUTE)) {
            return (bool) $request->attributes->get(self::REQUEST_ATTRIBUTE);
        }

        $evaluation = $this->evaluateIp((string) ($request->ip() ?? ''), emitWarnings: true);
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $evaluation['allowed']);

        return $evaluation['allowed'];
    }

    /**
     * Evaluate an arbitrary IP address against the active geofence configuration (used by both runtime and CLI diagnostics).
     *
     * @return array{
     *   allowed: bool,
     *   reason: string,
     *   country: ?string,
     *   lookup_status: ?string,
     *   stale: bool
     * }
     */
    public function evaluateIp(string $ip, bool $emitWarnings = false): array
    {
        if (! (bool) config('supplier_registration.geo.enabled', false)) {
            return [
                'allowed' => true,
                'reason' => 'disabled',
                'country' => null,
                'lookup_status' => null,
                'stale' => false,
            ];
        }

        $allowlistCidrs = IpBinaryMath::parseConfiguredCidrs(config('supplier_registration.geo.allowlist_cidrs', ''));
        if ($allowlistCidrs !== [] && IpBinaryMath::matchesAnyCidr($ip, $allowlistCidrs)) {
            return [
                'allowed' => true,
                'reason' => 'allowlist_cidr',
                'country' => null,
                'lookup_status' => null,
                'stale' => false,
            ];
        }

        $failOpen = (bool) config('supplier_registration.geo.fail_open', true);
        $allowedCountries = $this->parseAllowedCountries(config('supplier_registration.geo.allowed_countries', 'ID'));
        if ($allowedCountries === []) {
            if ($emitWarnings) {
                $this->warnOnce('empty_countries', 'registration_geo_allowed_countries_empty', [
                    'fail_open' => $failOpen,
                ]);
            }

            return [
                'allowed' => $failOpen,
                'reason' => $failOpen ? 'empty_countries_fail_open' : 'empty_countries_denied',
                'country' => null,
                'lookup_status' => null,
                'stale' => false,
            ];
        }

        $lookup = $this->database->lookup($ip);

        if ($emitWarnings && $lookup['stale']) {
            $this->warnOnce('stale', 'registration_geo_database_stale', [
                'synced_at' => $lookup['synced_at'],
                'stale_after_days' => (int) config('supplier_registration.geo.stale_after_days', 14),
            ]);
        }

        if ($lookup['status'] === 'private') {
            if ($emitWarnings && $failOpen && function_exists('app') && app()->isProduction()) {
                $this->warnOnce('private_prod', 'registration_geo_private_ip_fail_open', [
                    'fail_open' => true,
                ]);
            }

            return [
                'allowed' => $failOpen,
                'reason' => $failOpen ? 'private_fail_open' : 'private_denied',
                'country' => null,
                'lookup_status' => 'private',
                'stale' => false,
            ];
        }

        if ($lookup['status'] === 'unavailable') {
            if ($emitWarnings) {
                $this->warnOnce('unavailable', 'registration_geo_database_unavailable', [
                    'fail_open' => $failOpen,
                    'database_path' => basename($this->database->databasePath()),
                ]);
            }

            return [
                'allowed' => $failOpen,
                'reason' => $failOpen ? 'database_unavailable_fail_open' : 'database_unavailable_denied',
                'country' => null,
                'lookup_status' => 'unavailable',
                'stale' => false,
            ];
        }

        if ($lookup['status'] === 'invalid' || $lookup['status'] === 'not_found') {
            if ($emitWarnings) {
                $this->warnOnce($lookup['status'], 'registration_geo_country_unresolved', [
                    'lookup_status' => $lookup['status'],
                    'fail_open' => $failOpen,
                ]);
            }

            return [
                'allowed' => $failOpen,
                'reason' => $failOpen ? 'unresolved_fail_open' : 'unresolved_denied',
                'country' => null,
                'lookup_status' => $lookup['status'],
                'stale' => $lookup['stale'],
            ];
        }

        $country = (string) $lookup['country'];
        $allowed = in_array($country, $allowedCountries, true);

        return [
            'allowed' => $allowed,
            'reason' => $allowed ? 'country_allowed' : 'country_denied',
            'country' => $country,
            'lookup_status' => 'found',
            'stale' => $lookup['stale'],
        ];
    }

    /**
     * @return list<string>
     */
    public function parseAllowedCountries(mixed $raw): array
    {
        $entries = is_array($raw)
            ? $raw
            : explode(',', is_string($raw) ? $raw : '');

        $normalized = [];
        foreach ($entries as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            $code = strtoupper(trim($entry));
            if ($code !== 'ZZ' && preg_match('/\A[A-Z]{2}\z/', $code) === 1) {
                $normalized[] = $code;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Rate-limit health warnings so a missing/stale database never floods production logs.
     *
     * @param  array<string, mixed>  $context
     */
    private function warnOnce(string $bucket, string $event, array $context): void
    {
        $shouldLog = false;

        try {
            $shouldLog = Cache::add('supplier_registration:geo:warn:'.$bucket, true, self::WARNING_COOLDOWN_SECONDS);
        } catch (Throwable) {
            // Fall back to an in-process cooldown so a cache outage cannot cause log flooding.
            $now = time();
            $last = self::$processWarningTimestamps[$bucket] ?? 0;
            if (($now - $last) >= self::WARNING_COOLDOWN_SECONDS) {
                self::$processWarningTimestamps[$bucket] = $now;
                $shouldLog = true;
            }
        }

        if ($shouldLog) {
            Log::warning($event, $context);
        }
    }
}
