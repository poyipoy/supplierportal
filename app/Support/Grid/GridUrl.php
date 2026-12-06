<?php

namespace App\Support\Grid;

use InvalidArgumentException;

/**
 * Strict URL validator for typed grid payloads (href, action url, mmt_url, smart_panel_url).
 *
 * Allows only:
 * - safe root-relative paths starting with a single `/` (excluding `//...`, `/\...`, backslashes, and control chars)
 * - verified `http://` or `https://` URLs with a valid host and no embedded credentials.
 *
 * Unconditionally rejects `javascript:`, `data:`, `vbscript:`, protocol-relative `//evil.com`,
 * control-character obfuscation, and unknown schemes.
 */
final class GridUrl
{
    public static function assertSafe(string $url, string $context = 'url'): string
    {
        $trimmed = trim($url);

        if (! self::isSafe($trimmed)) {
            throw new InvalidArgumentException("Unsafe or unsupported URL in grid field [{$context}].");
        }

        return $trimmed;
    }

    public static function assertNullableSafe(?string $url, string $context = 'url'): ?string
    {
        if ($url === null) {
            return null;
        }

        return self::assertSafe($url, $context);
    }

    public static function isSafe(string $url): bool
    {
        if (
            $url === ''
            || ! mb_check_encoding($url, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F]|\p{Cc}|\p{Cf}|\s/u', $url) === 1
            || str_contains($url, '\\')
        ) {
            return false;
        }

        // Safe root-relative path: starts with a single `/` (never `//`).
        if (str_starts_with($url, '/')) {
            return ! str_starts_with($url, '//');
        }

        // Explicit verified http:// or https:// URL only.
        if (preg_match('/\Ahttps?:\/\//i', $url) !== 1) {
            return false;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? (string) $parts['host'] : '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            return false;
        }

        // Reject embedded userinfo credentials (e.g. https://trusted.com@evil.com).
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return true;
    }
}
