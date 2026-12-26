<?php

namespace App\Services\Geo;

/**
 * Pure-PHP binary IPv4/IPv6 math utilities (zero external dependencies).
 *
 * All binary representations are unsigned big-endian byte strings:
 * - IPv4: 4 bytes
 * - IPv6: 16 bytes
 * IPv4-mapped IPv6 addresses (::ffff:0:0/96) are unwrapped to 4-byte IPv4.
 */
final class IpBinaryMath
{
    private const IPV4_MAPPED_PREFIX = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF";

    /**
     * Validate and normalize an IP string into family (4|6) and big-endian binary bytes.
     *
     * @return array{family: 4|6, bin: string}|null
     */
    public static function normalize(string $ip): ?array
    {
        $trimmed = trim($ip);
        if ($trimmed === '') {
            return null;
        }

        $packed = @inet_pton($trimmed);
        if (! is_string($packed)) {
            return null;
        }

        $length = strlen($packed);
        if ($length === 4) {
            return ['family' => 4, 'bin' => $packed];
        }

        if ($length === 16) {
            if (substr($packed, 0, 12) === self::IPV4_MAPPED_PREFIX) {
                return ['family' => 4, 'bin' => substr($packed, 12, 4)];
            }

            return ['family' => 6, 'bin' => $packed];
        }

        return null;
    }

    /**
     * Determine whether an IP belongs to private, loopback, link-local, CGNAT, or reserved space.
     */
    public static function isPrivateOrReserved(string $ip): bool
    {
        $normalized = self::normalize($ip);
        if ($normalized === null) {
            return false;
        }

        $canonical = @inet_ntop($normalized['bin']);
        if (! is_string($canonical)) {
            return false;
        }

        if (filter_var($canonical, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        // Explicit RFC 6598 Shared Address Space (CGNAT: 100.64.0.0/10) guard across PHP builds.
        if ($normalized['family'] === 4) {
            $firstByte = ord($normalized['bin'][0]);
            $secondByte = ord($normalized['bin'][1]);
            if ($firstByte === 100 && ($secondByte & 0xC0) === 0x40) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strict outbound SSRF filter: rejects private, loopback, CGNAT, link-local,
     * RFC 6890 special-use (TEST-NET, benchmark, IETF protocol, discard), multicast,
     * NAT64, 6to4, Teredo, and IPv4-compatible IPv6 addresses.
     */
    public static function isNonRoutableForOutbound(string $ip): bool
    {
        $normalized = self::normalize($ip);
        if ($normalized === null) {
            return true;
        }

        if (self::isPrivateOrReserved($ip)) {
            return true;
        }

        $specialUseCidrs = $normalized['family'] === 4
            ? [
                '0.0.0.0/8',
                '100.64.0.0/10',
                '127.0.0.0/8',
                '169.254.0.0/16',
                '192.0.0.0/24',
                '192.0.2.0/24',
                '192.88.99.0/24',
                '198.18.0.0/15',
                '198.51.100.0/24',
                '203.0.113.0/24',
                '224.0.0.0/4',
                '240.0.0.0/4',
            ]
            : [
                '::/96',
                '::ffff:0:0:0/96',
                '64:ff9b::/96',
                '64:ff9b:1::/48',
                '100::/64',
                '2001::/32',
                '2001:2::/48',
                '2001:db8::/32',
                '2002::/16',
                'fc00::/7',
                'fe80::/10',
                'ff00::/8',
            ];

        return self::matchesAnyCidr($ip, $specialUseCidrs);
    }

    /**
     * Accept only explicit IPv4/IPv6 addresses or valid CIDR ranges (prefix >= 1); wildcards are rejected.
     *
     * @return list<string>
     */
    public static function parseConfiguredCidrs(mixed $raw): array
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

            $candidate = trim($entry);
            if ($candidate === '' || str_contains($candidate, '*')) {
                continue;
            }

            if (self::parseSingleCidr($candidate) === null) {
                continue;
            }

            $validated[] = $candidate;
        }

        return array_values(array_unique($validated));
    }

    /**
     * Check whether an IP matches any validated IP/CIDR entry.
     *
     * @param  list<string>  $cidrs
     */
    public static function matchesAnyCidr(string $ip, array $cidrs): bool
    {
        $target = self::normalize($ip);
        if ($target === null) {
            return false;
        }

        foreach ($cidrs as $cidr) {
            if (self::matchesNormalizedCidr($target, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute inclusive IPv4 end address for a 4-byte start address and host count.
     */
    public static function ipv4RangeEnd(string $startBin, int $count): ?string
    {
        if (strlen($startBin) !== 4 || $count < 1) {
            return null;
        }

        $add = $count - 1;
        $bytes = array_values(unpack('C4', $startBin) ?: []);
        if (count($bytes) !== 4) {
            return null;
        }

        $carry = $add;
        for ($i = 3; $i >= 0; $i--) {
            $sum = $bytes[$i] + ($carry & 0xFF);
            $bytes[$i] = $sum & 0xFF;
            $carry = ($carry >> 8) + ($sum >> 8);
        }

        if ($carry > 0) {
            return null;
        }

        return pack('C4', $bytes[0], $bytes[1], $bytes[2], $bytes[3]);
    }

    /**
     * Compute inclusive [start, end] 16-byte bounds for an IPv6 address and prefix length (0..128).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function ipv6PrefixBounds(string $bin, int $prefix): ?array
    {
        if (strlen($bin) !== 16 || $prefix < 0 || $prefix > 128) {
            return null;
        }

        $mask = self::prefixMask(16, $prefix);
        $start = $bin & $mask;
        $end = $start | (~$mask);

        return [$start, $end];
    }

    /**
     * Increment a big-endian unsigned binary string by 1. Returns null on overflow.
     */
    public static function addOne(string $bin): ?string
    {
        $len = strlen($bin);
        if ($len === 0) {
            return null;
        }

        for ($i = $len - 1; $i >= 0; $i--) {
            $val = ord($bin[$i]);
            if ($val < 255) {
                $bin[$i] = chr($val + 1);

                return $bin;
            }
            $bin[$i] = "\x00";
        }

        return null;
    }

    /**
     * Decrement a big-endian unsigned binary string by 1. Returns null on underflow.
     */
    public static function subOne(string $bin): ?string
    {
        $len = strlen($bin);
        if ($len === 0) {
            return null;
        }

        for ($i = $len - 1; $i >= 0; $i--) {
            $val = ord($bin[$i]);
            if ($val > 0) {
                $bin[$i] = chr($val - 1);

                return $bin;
            }
            $bin[$i] = "\xFF";
        }

        return null;
    }

    /**
     * Parse a single IP or CIDR into normalized network family, bytes, and effective prefix length.
     *
     * Handles IPv4-mapped IPv6 CIDRs strictly against their 128-bit syntax (accepting only /97../128
     * and mapping to IPv4 /1../32; rejecting /0../96 so /24 is never misapplied as IPv4).
     *
     * @return array{family: 4|6, bin: string, prefix: int}|null
     */
    private static function parseSingleCidr(string $cidr): ?array
    {
        $candidate = trim($cidr);
        if ($candidate === '' || str_contains($candidate, '*')) {
            return null;
        }

        [$address, $prefix] = array_pad(explode('/', $candidate, 2), 2, null);
        $rawPacked = @inet_pton(trim($address));
        if (! is_string($rawPacked)) {
            return null;
        }

        $rawLen = strlen($rawPacked);
        $isMappedV4 = $rawLen === 16 && substr($rawPacked, 0, 12) === self::IPV4_MAPPED_PREFIX;

        if ($rawLen === 4) {
            if ($prefix === null) {
                return ['family' => 4, 'bin' => $rawPacked, 'prefix' => 32];
            }
            if (preg_match('/\A[1-9]\d*\z/', $prefix) !== 1) {
                return null;
            }
            $prefixInt = (int) $prefix;
            if ($prefixInt < 1 || $prefixInt > 32) {
                return null;
            }

            return ['family' => 4, 'bin' => $rawPacked, 'prefix' => $prefixInt];
        }

        if ($rawLen === 16 && $isMappedV4) {
            $v4Bin = substr($rawPacked, 12, 4);
            if ($prefix === null) {
                return ['family' => 4, 'bin' => $v4Bin, 'prefix' => 32];
            }
            if (preg_match('/\A[1-9]\d*\z/', $prefix) !== 1) {
                return null;
            }
            $prefixInt = (int) $prefix;
            // Require /97../128 so the unwrapped IPv4 prefix is strictly /1../32 (rejecting /96 = 0.0.0.0/0 and < /96).
            if ($prefixInt < 97 || $prefixInt > 128) {
                return null;
            }

            return ['family' => 4, 'bin' => $v4Bin, 'prefix' => $prefixInt - 96];
        }

        if ($rawLen === 16) {
            if ($prefix === null) {
                return ['family' => 6, 'bin' => $rawPacked, 'prefix' => 128];
            }
            if (preg_match('/\A[1-9]\d*\z/', $prefix) !== 1) {
                return null;
            }
            $prefixInt = (int) $prefix;
            if ($prefixInt < 1 || $prefixInt > 128) {
                return null;
            }

            return ['family' => 6, 'bin' => $rawPacked, 'prefix' => $prefixInt];
        }

        return null;
    }

    /**
     * @param  array{family: 4|6, bin: string}  $target
     */
    private static function matchesNormalizedCidr(array $target, string $cidr): bool
    {
        $parsed = self::parseSingleCidr($cidr);
        if ($parsed === null || $parsed['family'] !== $target['family']) {
            return false;
        }

        $byteLen = $parsed['family'] === 4 ? 4 : 16;
        $maxBits = $byteLen * 8;

        if ($parsed['prefix'] === $maxBits) {
            return $target['bin'] === $parsed['bin'];
        }

        $mask = self::prefixMask($byteLen, $parsed['prefix']);

        return ($target['bin'] & $mask) === ($parsed['bin'] & $mask);
    }

    private static function prefixMask(int $byteLen, int $prefix): string
    {
        $fullBytes = intdiv($prefix, 8);
        $remBits = $prefix % 8;

        $mask = str_repeat("\xFF", $fullBytes);
        if ($remBits > 0) {
            $mask .= chr((0xFF << (8 - $remBits)) & 0xFF);
        }

        $padBytes = $byteLen - strlen($mask);
        if ($padBytes > 0) {
            $mask .= str_repeat("\x00", $padBytes);
        }

        return $mask;
    }
}
