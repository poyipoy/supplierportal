<?php

namespace App\Services\Geo;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;

/**
 * Downloads, SHA-256 verifies, and compiles official NRO Extended Delegated Statistics
 * (all 5 RIRs) into the local binary GeoIP index without any third-party SDK or API key.
 */
final class RirDelegatedStatsSyncService
{
    public const DEFAULT_MAX_CHECKSUM_BYTES = 65_536; // 64 KiB

    public const DEFAULT_MAX_SOURCE_BYTES = 134_217_728; // 128 MiB

    private const MAX_DOWNLOAD_ATTEMPTS = 5;

    /** @var null|Closure(string): list<string> */
    private readonly ?Closure $dnsResolver;

    /**
     * @param  null|callable(string): list<string>  $dnsResolver  Optional injectable DNS resolver for deterministic testing.
     */
    public function __construct(
        private readonly RirCountryDatabase $database,
        ?callable $dnsResolver = null,
    ) {
        $this->dnsResolver = $dnsResolver !== null ? Closure::fromCallable($dnsResolver) : null;
    }

    /**
     * @return array{
     *   status: 'updated'|'unchanged',
     *   source_sha256: string,
     *   v4_count: int,
     *   v6_count: int,
     *   id_v4_count: ?int,
     *   id_v6_count: ?int,
     *   bytes: int,
     *   database_path: string
     * }
     */
    public function sync(
        ?string $sourceUrl = null,
        ?string $checksumUrl = null,
        bool $force = false,
        ?int $timeoutSeconds = null,
        ?int $maxSourceBytes = null,
        ?int $minV4Records = null,
        ?int $minV6Records = null,
    ): array {
        $resolvedSourceUrl = trim((string) ($sourceUrl ?? config('supplier_registration.geo.source_url', '')));
        $resolvedChecksumUrl = trim((string) ($checksumUrl ?? config('supplier_registration.geo.checksum_url', '')));

        $allowedHosts = $this->parseAllowedHosts(config('supplier_registration.geo.allowed_hosts', 'ftp.ripe.net,ftp.apnic.net'));
        if ($allowedHosts === []) {
            throw new RuntimeException('GeoIP allowed hosts configuration must contain at least one valid hostname.');
        }

        $sourceHost = $this->assertAllowedHttpsUrl($resolvedSourceUrl, 'source', $allowedHosts);
        $checksumHost = $this->assertAllowedHttpsUrl($resolvedChecksumUrl, 'checksum', $allowedHosts);

        if ($sourceHost !== $checksumHost) {
            throw new RuntimeException('GeoIP source and checksum URLs must share the same host.');
        }

        $pinnedIp = $this->resolveAndValidatePublicIp($sourceHost);

        $timeout = max(5, $timeoutSeconds ?? (int) config('supplier_registration.geo.sync_timeout_seconds', 300));
        $lockTtl = max(1800, (self::MAX_DOWNLOAD_ATTEMPTS * $timeout) + 120);

        $lock = null;
        try {
            $lock = Cache::lock('supplier_registration:geo:sync', $lockTtl);
            if (! $lock->get()) {
                throw new RuntimeException('Another GeoIP sync is already in progress.');
            }
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RuntimeException('Unable to acquire GeoIP sync lock: '.$exception->getMessage(), 0, $exception);
        }

        try {
            return $this->performSync(
                $resolvedSourceUrl,
                $resolvedChecksumUrl,
                $sourceHost,
                $pinnedIp,
                $allowedHosts,
                $force,
                $timeout,
                $maxSourceBytes,
                $minV4Records,
                $minV6Records,
            );
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Never mask a sync result or upstream exception if cache release fails transiently.
            }
        }
    }

    /**
     * @param  list<string>  $allowedHosts
     * @return array{
     *   status: 'updated'|'unchanged',
     *   source_sha256: string,
     *   v4_count: int,
     *   v6_count: int,
     *   id_v4_count: ?int,
     *   id_v6_count: ?int,
     *   bytes: int,
     *   database_path: string
     * }
     */
    private function performSync(
        string $resolvedSourceUrl,
        string $resolvedChecksumUrl,
        string $host,
        string $pinnedIp,
        array $allowedHosts,
        bool $force,
        int $timeout,
        ?int $maxSourceBytes,
        ?int $minV4Records,
        ?int $minV6Records,
    ): array {
        $maxChecksumBytes = max(128, (int) config('supplier_registration.geo.max_checksum_bytes', self::DEFAULT_MAX_CHECKSUM_BYTES));
        $maxBytes = max(1, $maxSourceBytes ?? (int) config('supplier_registration.geo.max_source_bytes', self::DEFAULT_MAX_SOURCE_BYTES));

        $checksumAbortError = null;
        $checksumOptions = $this->hardenedHttpOptions($host, $pinnedIp, $allowedHosts, $maxChecksumBytes, 'checksum', $checksumAbortError);
        $checksumOptions['on_headers'] = static function (ResponseInterface $response) use ($maxChecksumBytes, &$checksumAbortError): void {
            $len = $response->getHeaderLine('Content-Length');
            if ($len !== '' && ctype_digit($len) && (int) $len > $maxChecksumBytes) {
                $checksumAbortError = "GeoIP checksum response exceeds maximum allowed size ({$maxChecksumBytes} bytes).";
                throw new RuntimeException($checksumAbortError);
            }
        };

        try {
            $checksumResponse = Http::timeout(min($timeout, 30))
                ->withOptions($checksumOptions)
                ->get($resolvedChecksumUrl);
        } catch (ConnectionException $exception) {
            if ($checksumAbortError !== null) {
                throw new RuntimeException($checksumAbortError, 0, $exception);
            }

            throw new RuntimeException('Failed to fetch NRO SHA-256 checksum: '.$exception->getMessage(), 0, $exception);
        }

        if (! $checksumResponse->successful()) {
            throw new RuntimeException("Failed to fetch NRO SHA-256 checksum (HTTP {$checksumResponse->status()}).");
        }

        $checksumBody = $checksumResponse->body();
        if (strlen($checksumBody) > $maxChecksumBytes) {
            throw new RuntimeException("Checksum response exceeds maximum allowed size ({$maxChecksumBytes} bytes).");
        }

        $expectedSha256 = $this->parseSha256($checksumBody);
        if ($expectedSha256 === null) {
            throw new RuntimeException('Unable to parse valid SHA-256 digest from checksum response.');
        }

        $existingMeta = $this->database->inspectMetadata();
        if (! $force && $existingMeta !== null && hash_equals($existingMeta['source_sha256'], $expectedSha256) && $this->database->verifyIntegrity()) {
            return [
                'status' => 'unchanged',
                'source_sha256' => $expectedSha256,
                'v4_count' => $existingMeta['v4_count'],
                'v6_count' => $existingMeta['v6_count'],
                'id_v4_count' => null,
                'id_v6_count' => null,
                'bytes' => $existingMeta['file_size'],
                'database_path' => $this->database->databasePath(),
            ];
        }

        $directory = dirname($this->database->databasePath());
        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Failed to create GeoIP storage directory.');
        }

        $tmpStatsPath = $directory.DIRECTORY_SEPARATOR.'nro-stats.tmp.'.getmypid().'.'.bin2hex(random_bytes(8));

        try {
            $this->downloadStatsWithResume(
                $resolvedSourceUrl,
                $tmpStatsPath,
                $host,
                $pinnedIp,
                $allowedHosts,
                $timeout,
                $maxBytes,
            );

            clearstatcache(true, $tmpStatsPath);
            if (! is_file($tmpStatsPath) || is_link($tmpStatsPath)) {
                throw new RuntimeException('Downloaded NRO delegated statistics temporary file was not created.');
            }

            if (DIRECTORY_SEPARATOR !== '\\') {
                @chmod($tmpStatsPath, 0640);
            }

            $downloadedSize = @filesize($tmpStatsPath);
            if ($downloadedSize === false || $downloadedSize === 0) {
                throw new RuntimeException('Downloaded NRO delegated statistics file is empty.');
            }

            if ($downloadedSize > $maxBytes) {
                throw new RuntimeException("Downloaded NRO delegated statistics exceeds maximum allowed size ({$maxBytes} bytes).");
            }

            // SHA-256 is verified directly against the same open descriptor during streaming compilation (no TOCTOU).
            $compiled = $this->database->compileFromStatsFile(
                $tmpStatsPath,
                $expectedSha256,
                $this->database->databasePath(),
                minV4Records: $minV4Records,
                minV6Records: $minV6Records,
            );

            return [
                'status' => 'updated',
                'source_sha256' => $expectedSha256,
                'v4_count' => $compiled['v4_count'],
                'v6_count' => $compiled['v6_count'],
                'id_v4_count' => $compiled['id_v4_count'],
                'id_v6_count' => $compiled['id_v6_count'],
                'bytes' => $compiled['bytes'],
                'database_path' => $this->database->databasePath(),
            ];
        } finally {
            if (is_file($tmpStatsPath)) {
                @unlink($tmpStatsPath);
            }
        }
    }

    public function parseSha256(string $body): ?string
    {
        foreach (preg_split('/\R/', trim($body)) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if (preg_match('/\A([0-9a-f]{64})\z/i', $trimmed, $m) === 1) {
                return strtolower($m[1]);
            }

            if (preg_match('/\A([0-9a-f]{64})\s+\*?\S+\z/i', $trimmed, $m) === 1) {
                return strtolower($m[1]);
            }

            if (preg_match('/\ASHA256\s*\([^)]+\)\s*=\s*([0-9a-f]{64})\z/i', $trimmed, $m) === 1) {
                return strtolower($m[1]);
            }
        }

        return null;
    }

    /**
     * Download the NRO stats file with automatic HTTP Range (206) resume across transient TCP resets
     * and multi-chunk partial responses.
     *
     * @param  list<string>  $allowedHosts
     */
    private function downloadStatsWithResume(
        string $sourceUrl,
        string $targetPath,
        string $host,
        string $pinnedIp,
        array $allowedHosts,
        int $timeout,
        int $maxBytes,
        int $maxAttempts = self::MAX_DOWNLOAD_ATTEMPTS,
    ): void {
        $committedEtag = null;
        $lastError = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            clearstatcache(true, $targetPath);
            $offset = is_file($targetPath) ? (int) (@filesize($targetPath) ?: 0) : 0;
            if ($offset >= $maxBytes) {
                throw new RuntimeException("Downloaded NRO delegated statistics exceeds maximum allowed size ({$maxBytes} bytes).");
            }

            $remainingBudget = $maxBytes - $offset;
            $sinkPath = $offset > 0
                ? $targetPath.'.part.'.bin2hex(random_bytes(4))
                : $targetPath;

            $responseStatus = null;
            $responseEtag = null;
            /** @var array{start: int, end: int, total: ?int}|null $rangeMeta */
            $rangeMeta = null;
            $abortError = null;
            $effectiveCap = $offset > 0 ? $remainingBudget : $maxBytes;

            $options = $this->hardenedHttpOptions($host, $pinnedIp, $allowedHosts, $maxBytes, 'source', $abortError, $effectiveCap);
            $options['on_headers'] = static function (ResponseInterface $response) use (
                &$responseStatus,
                &$responseEtag,
                &$rangeMeta,
                &$abortError,
                &$effectiveCap,
                $offset,
                $maxBytes,
                $remainingBudget,
            ): void {
                $responseStatus = $response->getStatusCode();
                $headerEtag = trim($response->getHeaderLine('ETag'));
                // RFC 9110 §13.1.5: only strong ETags are valid for If-Range.
                if ($headerEtag !== '' && ! str_starts_with($headerEtag, 'W/') && ! str_starts_with($headerEtag, 'w/')) {
                    $responseEtag = $headerEtag;
                }

                if ($responseStatus === 200) {
                    $effectiveCap = $maxBytes;
                } elseif ($responseStatus === 206) {
                    $effectiveCap = $remainingBudget;
                    $parsedRange = self::parseContentRange($response->getHeaderLine('Content-Range'));
                    if ($parsedRange !== null
                        && $parsedRange['start'] === $offset
                        && $parsedRange['end'] >= $offset
                        && ($parsedRange['total'] === null || ($parsedRange['end'] < $parsedRange['total'] && $parsedRange['total'] <= $maxBytes))) {
                        $rangeMeta = $parsedRange;
                    }
                }

                if ($responseStatus === 200 || $responseStatus === 206) {
                    $contentLength = $response->getHeaderLine('Content-Length');
                    if ($contentLength !== '' && ctype_digit($contentLength)) {
                        $projected = ($responseStatus === 206 ? $offset : 0) + (int) $contentLength;
                        if ($projected > $maxBytes) {
                            $abortError = "GeoIP source response exceeds maximum allowed size ({$maxBytes} bytes).";
                            throw new RuntimeException($abortError);
                        }
                    }
                }
            };

            $request = Http::timeout($timeout)->withOptions($options);
            if ($offset > 0) {
                $headers = ['Range' => "bytes={$offset}-"];
                if ($committedEtag !== null) {
                    $headers['If-Range'] = $committedEtag;
                }
                $request = $request->withHeaders($headers);
            }

            try {
                try {
                    $response = $request->sink($sinkPath)->get($sourceUrl);
                } catch (ConnectionException $exception) {
                    if ($abortError !== null) {
                        throw new RuntimeException($abortError, 0, $exception);
                    }

                    $lastError = $exception->getMessage();

                    // Preserve partial bytes only when status (and Content-Range start for 206) were verified in on_headers.
                    if ($offset > 0 && $sinkPath !== $targetPath && is_file($sinkPath)) {
                        clearstatcache(true, $sinkPath);
                        if ($responseStatus === 206 && $rangeMeta !== null && (@filesize($sinkPath) ?: 0) > 0) {
                            $this->appendFileAndUnlink($sinkPath, $targetPath);
                        }
                    } elseif ($offset === 0) {
                        if ($responseStatus === 200 && is_file($targetPath) && (@filesize($targetPath) ?: 0) > 0) {
                            $committedEtag = $responseEtag;
                        } elseif (is_file($targetPath)) {
                            @unlink($targetPath);
                            $committedEtag = null;
                        }
                    }

                    if ($attempt < $maxAttempts) {
                        continue;
                    }

                    throw new RuntimeException('Failed to download NRO delegated statistics: '.$exception->getMessage(), 0, $exception);
                }

                $status = $response->status();
                if ($offset > 0 && $sinkPath !== $targetPath) {
                    if ($status === 206) {
                        $parsedRange = $rangeMeta ?? self::parseContentRange((string) $response->header('Content-Range'));
                        clearstatcache(true, $sinkPath);
                        $chunkBytes = is_file($sinkPath) ? (int) (@filesize($sinkPath) ?: 0) : 0;

                        if ($parsedRange !== null
                            && $parsedRange['start'] === $offset
                            && $parsedRange['end'] >= $offset
                            && ($parsedRange['total'] === null || ($parsedRange['end'] < $parsedRange['total'] && $parsedRange['total'] <= $maxBytes))
                            && $chunkBytes === ($parsedRange['end'] - $parsedRange['start'] + 1)) {
                            $this->appendFileAndUnlink($sinkPath, $targetPath, $chunkBytes);

                            // If server sent a bounded partial chunk, keep looping until the final byte arrives.
                            if ($parsedRange['total'] !== null && ($parsedRange['end'] + 1) < $parsedRange['total']) {
                                $lastError = 'Incomplete 206 chunk sequence';

                                continue;
                            }

                            return;
                        }

                        $lastError = 'Invalid or truncated HTTP 206 Content-Range response';
                        @unlink($targetPath);
                        $committedEtag = null;

                        continue;
                    }

                    if ($status === 200) {
                        if (is_file($targetPath)) {
                            @unlink($targetPath);
                        }
                        if (! @rename($sinkPath, $targetPath)) {
                            throw new RuntimeException('Failed to replace temporary NRO statistics file.');
                        }
                        $committedEtag = $responseEtag;

                        return;
                    }

                    if ($status === 416) {
                        $lastError = 'HTTP 416 Range Not Satisfiable';
                        @unlink($targetPath);
                        $committedEtag = null;

                        continue;
                    }

                    throw new RuntimeException("Failed to download NRO delegated statistics (HTTP {$status}).");
                }

                if ($status !== 200) {
                    throw new RuntimeException("Failed to download NRO delegated statistics (HTTP {$status}).");
                }

                $committedEtag = $responseEtag;

                return;
            } finally {
                if ($sinkPath !== $targetPath && is_file($sinkPath)) {
                    @unlink($sinkPath);
                }
            }
        }

        throw new RuntimeException(
            'Failed to download NRO delegated statistics after retries'.($lastError !== null ? ': '.$lastError : '.'),
        );
    }

    /**
     * @return array{start: int, end: int, total: ?int}|null
     */
    private static function parseContentRange(string $header): ?array
    {
        if (preg_match('/\Abytes\s+(\d+)-(\d+)\/(\d+|\*)\z/i', trim($header), $m) !== 1) {
            return null;
        }

        return [
            'start' => (int) $m[1],
            'end' => (int) $m[2],
            'total' => $m[3] === '*' ? null : (int) $m[3],
        ];
    }

    private function appendFileAndUnlink(string $partPath, string $targetPath, ?int $expectedBytes = null): void
    {
        clearstatcache(true, $partPath);
        $sourceBytes = $expectedBytes ?? (int) (@filesize($partPath) ?: 0);

        $in = @fopen($partPath, 'rb');
        $out = @fopen($targetPath, 'ab');
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($partPath);

            throw new RuntimeException('Failed to assemble resumed NRO delegated statistics file.');
        }

        try {
            $copied = stream_copy_to_stream($in, $out);
            $flushed = fflush($out);
            if ($copied === false || ! $flushed || ($sourceBytes > 0 && $copied !== $sourceBytes)) {
                throw new RuntimeException('Short write while assembling resumed NRO delegated statistics file.');
            }
        } finally {
            fclose($in);
            fclose($out);
            @unlink($partPath);
        }
    }

    /**
     * @param  list<string>  $allowedHosts
     * @return array<string, mixed>
     */
    private function hardenedHttpOptions(
        string $host,
        string $pinnedIp,
        array $allowedHosts,
        int $maxBytes,
        string $label,
        ?string &$abortError,
        ?int &$dynamicCap = null,
    ): array {
        $curlOptions = [];
        if (defined('CURLOPT_RESOLVE')) {
            $formattedIp = str_contains($pinnedIp, ':') ? "[{$pinnedIp}]" : $pinnedIp;
            $curlOptions[CURLOPT_RESOLVE] = ["{$host}:443:{$formattedIp}"];
        }

        return [
            'verify' => true,
            'proxy' => '',
            'connect_timeout' => 15,
            'decode_content' => false,
            'curl' => $curlOptions,
            'allow_redirects' => [
                'max' => 3,
                'strict' => true,
                'protocols' => ['https'],
                'on_redirect' => function (RequestInterface $request, ResponseInterface $response, UriInterface $uri) use ($allowedHosts, $label, &$abortError): void {
                    try {
                        $redirectHost = $this->assertAllowedHttpsUrl((string) $uri, $label.' redirect', $allowedHosts);
                        $this->resolveAndValidatePublicIp($redirectHost);
                    } catch (RuntimeException $exception) {
                        $abortError = $exception->getMessage();

                        throw $exception;
                    }
                },
            ],
            'progress' => static function (int|float $downloadTotal, int|float $downloadedBytes) use ($maxBytes, $label, &$abortError, &$dynamicCap): void {
                $limit = $dynamicCap ?? $maxBytes;
                if (($downloadTotal > 0 && $downloadTotal > $limit) || $downloadedBytes > $limit) {
                    $abortError = "GeoIP {$label} response exceeds maximum allowed size ({$limit} bytes).";
                    throw new RuntimeException($abortError);
                }
            },
        ];
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    private function assertAllowedHttpsUrl(string $url, string $label, array $allowedHosts): string
    {
        $parsed = parse_url($url);
        if (! is_array($parsed)
            || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https'
            || trim((string) ($parsed['host'] ?? '')) === '') {
            throw new RuntimeException("GeoIP {$label} URL must be a valid HTTPS URL.");
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            throw new RuntimeException("GeoIP {$label} URL must not contain credentials.");
        }

        if (isset($parsed['port']) && (int) $parsed['port'] !== 443) {
            throw new RuntimeException("GeoIP {$label} URL must use standard HTTPS port 443.");
        }

        $rawHost = strtolower(rtrim(trim((string) $parsed['host']), '.'));
        $unbracketed = trim($rawHost, '[]');

        if ($rawHost !== $unbracketed
            || filter_var($unbracketed, FILTER_VALIDATE_IP) !== false
            || ip2long($unbracketed) !== false
            || preg_match('/\A[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/', $rawHost) !== 1) {
            throw new RuntimeException("GeoIP {$label} URL must use an allowlisted hostname, not an IP literal.");
        }

        if (! in_array($rawHost, $allowedHosts, true)) {
            throw new RuntimeException("GeoIP {$label} URL host [{$rawHost}] is not in the configured allowlist.");
        }

        return $rawHost;
    }

    private function resolveAndValidatePublicIp(string $host): string
    {
        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            throw new RuntimeException("Unable to resolve public IP address for GeoIP host [{$host}].");
        }

        $selected = null;
        foreach ($ips as $ip) {
            if (IpBinaryMath::isNonRoutableForOutbound($ip)) {
                throw new RuntimeException("GeoIP host [{$host}] resolved to a non-routable or reserved IP address.");
            }
            if ($selected === null) {
                $selected = $ip;
            }
        }

        return (string) $selected;
    }

    /**
     * @return list<string>
     */
    private function resolveHostIps(string $host): array
    {
        if ($this->dnsResolver !== null) {
            return ($this->dnsResolver)($host);
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip']) && is_string($record['ip'])) {
                    $ips[] = $record['ip'];
                } elseif (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = array_values(array_filter($fallback, 'is_string'));
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * @return list<string>
     */
    private function parseAllowedHosts(mixed $raw): array
    {
        $entries = is_array($raw)
            ? $raw
            : explode(',', is_string($raw) ? $raw : '');

        $hosts = [];
        foreach ($entries as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            $host = strtolower(rtrim(trim($entry), '.'));
            if ($host !== ''
                && filter_var($host, FILTER_VALIDATE_IP) === false
                && ip2long($host) === false
                && preg_match('/\A[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/', $host) === 1) {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }
}
