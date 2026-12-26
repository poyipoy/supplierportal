<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

class TrustProxies extends Middleware
{
    /**
     * Resolve validated IP/CIDR proxies from cached configuration rather than
     * calling env() during bootstrap/app.php registration.
     *
     * @return array<int, string>|string|null
     */
    protected function proxies()
    {
        $explicit = parent::proxies();
        if ($explicit !== null && $explicit !== [] && $explicit !== '') {
            return $explicit;
        }

        $configured = self::parseConfiguredProxies(config('auth_security.trusted_proxies', ''));

        return $configured !== [] ? $configured : null;
    }

    /**
     * Accept only explicit IPv4/IPv6 addresses or valid CIDR ranges; wildcards are rejected.
     *
     * @return list<string>
     */
    public static function parseConfiguredProxies(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) === '') {
            return [];
        }

        $entries = is_array($raw)
            ? $raw
            : explode(',', is_string($raw) ? $raw : '');

        $validated = [];
        foreach ($entries as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $proxy = trim($entry);
            if ($proxy === '') {
                continue;
            }

            [$address, $prefix] = array_pad(explode('/', $proxy, 2), 2, null);

            $packed = @inet_pton($address);
            if (! is_string($packed)) {
                continue;
            }

            if ($prefix !== null) {
                // Reject zero, leading-zero (/024), negative, and out-of-range prefixes.
                if (preg_match('/\A[1-9]\d*\z/', $prefix) !== 1) {
                    continue;
                }

                $prefixInt = (int) $prefix;
                $isMappedIpv4 = strlen($packed) === 16
                    && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF";

                if ($isMappedIpv4) {
                    // IPv4-mapped IPv6 CIDRs must be /97../128; <= /96 would match all IPv4 hosts.
                    if ($prefixInt < 97 || $prefixInt > 128) {
                        continue;
                    }
                } else {
                    $maximum = strlen($packed) === 16 ? 128 : 32;
                    if ($prefixInt < 1 || $prefixInt > $maximum) {
                        continue;
                    }
                }
            }

            $validated[] = $proxy;
        }

        return array_values(array_unique($validated));
    }
}
