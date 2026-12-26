<?php

namespace App\Services\Geo;

use RuntimeException;

/**
 * Pure-PHP binary IP-to-country database compiled from NRO Extended Delegated Statistics.
 *
 * File format v2 (single self-contained atomic binary file `rir-country.bin`):
 *   Header (96 bytes):
 *     0..7   : Magic "ADASIGEO" (8B)
 *     8..9   : Format version uint16 BE (2)
 *     10..11 : Reserved uint16 BE (0)
 *     12..19 : synced_at Unix timestamp uint64 BE
 *     20..23 : v4_count uint32 BE
 *     24..27 : v6_count uint32 BE
 *     28..59 : source_sha256 raw 32B (SHA-256 of verified NRO source file)
 *     60..91 : body_sha256 raw 32B (SHA-256 of IPv4 + IPv6 record tables)
 *     92..95 : header_crc32 uint32 BE (CRC32 of bytes 0..91)
 *   IPv4 table: v4_count records x 10B ([4B start][4B end][2B cc]) — strictly sorted & disjoint
 *   IPv6 table: v6_count records x 34B ([16B start][16B end][2B cc]) — strictly sorted & disjoint
 */
final class RirCountryDatabase
{
    public const MAGIC = 'ADASIGEO';

    public const FORMAT_VERSION = 2;

    public const HEADER_SIZE = 96;

    public const V4_RECORD_SIZE = 10;

    public const V6_RECORD_SIZE = 34;

    public const FILENAME = 'rir-country.bin';

    public const DEFAULT_MIN_V4_RECORDS = 10_000;

    public const DEFAULT_MIN_V6_RECORDS = 1_000;

    private const MAX_FUTURE_SKEW_SECONDS = 300;

    private readonly ?string $explicitDatabasePath;

    private readonly ?int $explicitStaleAfterDays;

    public function __construct(?string $databasePath = null, ?int $staleAfterDays = null)
    {
        $this->explicitDatabasePath = ($databasePath !== null && $databasePath !== '') ? $databasePath : null;
        $this->explicitStaleAfterDays = $staleAfterDays !== null ? max(1, $staleAfterDays) : null;
    }

    public function databasePath(): string
    {
        if ($this->explicitDatabasePath !== null) {
            return $this->explicitDatabasePath;
        }

        $dir = rtrim((string) $this->readConfig('supplier_registration.geo.storage_path', ''), '/\\');
        if ($dir === '') {
            $dir = function_exists('storage_path') ? storage_path('app/private/geoip') : sys_get_temp_dir();
        }

        return $dir.DIRECTORY_SEPARATOR.self::FILENAME;
    }

    private function staleAfterDays(): int
    {
        if ($this->explicitStaleAfterDays !== null) {
            return $this->explicitStaleAfterDays;
        }

        return max(1, (int) $this->readConfig('supplier_registration.geo.stale_after_days', 14));
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        if (function_exists('app') && app()->bound('config')) {
            return config($key, $default);
        }

        return $default;
    }

    /**
     * Look up an IP address against the compiled binary database using constant-memory fseek binary search.
     *
     * @return array{
     *   status: 'found'|'not_found'|'private'|'invalid'|'unavailable',
     *   country: ?string,
     *   synced_at: ?int,
     *   stale: bool
     * }
     */
    public function lookup(string $ip): array
    {
        $normalized = IpBinaryMath::normalize($ip);
        if ($normalized === null) {
            return ['status' => 'invalid', 'country' => null, 'synced_at' => null, 'stale' => false];
        }

        if (IpBinaryMath::isPrivateOrReserved($ip)) {
            return ['status' => 'private', 'country' => null, 'synced_at' => null, 'stale' => false];
        }

        $dbPath = $this->databasePath();
        if (is_link($dbPath) || ! is_file($dbPath) || ! is_readable($dbPath)) {
            return ['status' => 'unavailable', 'country' => null, 'synced_at' => null, 'stale' => false];
        }

        $fp = @fopen($dbPath, 'rb');
        if ($fp === false) {
            return ['status' => 'unavailable', 'country' => null, 'synced_at' => null, 'stale' => false];
        }

        try {
            $meta = $this->readValidatedHeader($fp);
            if ($meta === null) {
                return ['status' => 'unavailable', 'country' => null, 'synced_at' => null, 'stale' => false];
            }

            if ($normalized['family'] === 4) {
                $search = $this->binarySearch(
                    $fp,
                    self::HEADER_SIZE,
                    $meta['v4_count'],
                    self::V4_RECORD_SIZE,
                    4,
                    $normalized['bin'],
                );
            } else {
                $v6Offset = self::HEADER_SIZE + ($meta['v4_count'] * self::V4_RECORD_SIZE);
                $search = $this->binarySearch(
                    $fp,
                    $v6Offset,
                    $meta['v6_count'],
                    self::V6_RECORD_SIZE,
                    16,
                    $normalized['bin'],
                );
            }

            if (! $search['ok']) {
                return ['status' => 'unavailable', 'country' => null, 'synced_at' => $meta['synced_at'], 'stale' => $meta['stale']];
            }

            return [
                'status' => $search['country'] !== null ? 'found' : 'not_found',
                'country' => $search['country'],
                'synced_at' => $meta['synced_at'],
                'stale' => $meta['stale'],
            ];
        } finally {
            fclose($fp);
        }
    }

    /**
     * Read and validate only the 96-byte header of the compiled binary database.
     *
     * @return array{
     *   version: int,
     *   synced_at: int,
     *   stale: bool,
     *   age_days: float,
     *   v4_count: int,
     *   v6_count: int,
     *   source_sha256: string,
     *   body_sha256: string,
     *   file_size: int
     * }|null
     */
    public function inspectMetadata(?string $path = null): ?array
    {
        $targetPath = $path ?? $this->databasePath();
        if (is_link($targetPath) || ! is_file($targetPath) || ! is_readable($targetPath)) {
            return null;
        }

        $fp = @fopen($targetPath, 'rb');
        if ($fp === false) {
            return null;
        }

        try {
            return $this->readValidatedHeader($fp);
        } finally {
            fclose($fp);
        }
    }

    /**
     * Stream-verify the binary database header CRC32 and full record-table SHA-256 integrity.
     */
    public function verifyIntegrity(?string $path = null): bool
    {
        $targetPath = $path ?? $this->databasePath();
        if (is_link($targetPath) || ! is_file($targetPath) || ! is_readable($targetPath)) {
            return false;
        }

        $fp = @fopen($targetPath, 'rb');
        if ($fp === false) {
            return false;
        }

        try {
            $meta = $this->readValidatedHeader($fp);
            if ($meta === null) {
                return false;
            }

            if (fseek($fp, self::HEADER_SIZE, SEEK_SET) !== 0) {
                return false;
            }

            $hashCtx = hash_init('sha256');
            $remaining = $meta['file_size'] - self::HEADER_SIZE;

            while ($remaining > 0) {
                $chunk = fread($fp, min(65_536, $remaining));
                if (! is_string($chunk) || $chunk === '') {
                    return false;
                }
                hash_update($hashCtx, $chunk);
                $remaining -= strlen($chunk);
            }

            return hash_equals($meta['body_sha256'], strtolower(hash_final($hashCtx)));
        } finally {
            fclose($fp);
        }
    }

    /**
     * Stream-parse an NRO Extended Delegated Statistics text file and atomically write a compiled binary index.
     *
     * @return array{v4_count: int, v6_count: int, id_v4_count: int, id_v6_count: int, bytes: int, synced_at: int}
     */
    public function compileFromStatsFile(
        string $statsFilePath,
        string $sourceSha256Hex,
        ?string $outputPath = null,
        ?int $syncedAt = null,
        ?int $minV4Records = null,
        ?int $minV6Records = null,
    ): array {
        $targetPath = $outputPath ?? $this->databasePath();
        $shaClean = strtolower(trim($sourceSha256Hex));
        if (preg_match('/\A[0-9a-f]{64}\z/', $shaClean) !== 1) {
            throw new RuntimeException('Invalid source SHA-256 digest provided for GeoIP compilation.');
        }

        if (is_link($statsFilePath) || ! is_file($statsFilePath) || ! is_readable($statsFilePath)) {
            throw new RuntimeException('NRO delegated statistics file is missing or unreadable.');
        }

        $minV4 = $minV4Records ?? (int) $this->readConfig('supplier_registration.geo.min_v4_records', self::DEFAULT_MIN_V4_RECORDS);
        $minV6 = $minV6Records ?? (int) $this->readConfig('supplier_registration.geo.min_v6_records', self::DEFAULT_MIN_V6_RECORDS);
        $maxRawRecords = 2_000_000;

        // Pack each raw range as [start][~end][cc] so native SORT_STRING orders by (start ASC, end DESC).
        $rawV4 = [];
        $rawV6 = [];
        $rawCount = 0;

        $reader = @fopen($statsFilePath, 'rb');
        if ($reader === false) {
            throw new RuntimeException('Failed to open NRO delegated statistics file for reading.');
        }

        // Hash the exact bytes read from this open descriptor to eliminate verify-to-compile TOCTOU.
        $hashCtx = hash_init('sha256');

        try {
            while (($chunk = fgets($reader, 1024)) !== false) {
                hash_update($hashCtx, $chunk);

                // Drain oversized lines without buffering unbounded strings in memory.
                // Only treat a chunk without "\n" as oversized if additional bytes actually exist before EOF.
                if (! str_ends_with($chunk, "\n") && ! feof($reader)) {
                    $oversized = false;
                    while (($extra = fgets($reader, 4096)) !== false) {
                        if ($extra !== '') {
                            $oversized = true;
                            hash_update($hashCtx, $extra);
                        }
                        if (str_ends_with($extra, "\n")) {
                            break;
                        }
                    }

                    if ($oversized) {
                        continue;
                    }
                }

                $trimmed = trim($chunk);
                if ($trimmed === '' || $trimmed[0] === '#') {
                    continue;
                }

                $parts = explode('|', $trimmed);
                if (count($parts) < 7) {
                    continue;
                }

                $cc = strtoupper($parts[1]);
                $type = $parts[2];
                $startStr = $parts[3];
                $valueStr = $parts[4];
                $status = strtolower($parts[6]);

                if ($status !== 'allocated' && $status !== 'assigned') {
                    continue;
                }

                if ($cc === 'ZZ' || preg_match('/\A[A-Z]{2}\z/', $cc) !== 1) {
                    continue;
                }

                if ($type === 'ipv4') {
                    if (preg_match('/\A[1-9]\d*\z/', $valueStr) !== 1) {
                        continue;
                    }
                    $countInt = (int) $valueStr;
                    if ($countInt < 1 || $countInt >= 4_294_967_296) {
                        continue;
                    }
                    $startBin = @inet_pton($startStr);
                    if (! is_string($startBin) || strlen($startBin) !== 4) {
                        continue;
                    }
                    $endBin = IpBinaryMath::ipv4RangeEnd($startBin, $countInt);
                    if ($endBin === null) {
                        continue;
                    }
                    $rawV4[] = $startBin.(~$endBin).$cc;
                    $rawCount++;
                } elseif ($type === 'ipv6') {
                    if (preg_match('/\A[1-9]\d*\z/', $valueStr) !== 1) {
                        continue;
                    }
                    $prefixInt = (int) $valueStr;
                    if ($prefixInt < 1 || $prefixInt > 128) {
                        continue;
                    }
                    $startBin = @inet_pton($startStr);
                    if (! is_string($startBin) || strlen($startBin) !== 16) {
                        continue;
                    }
                    $bounds = IpBinaryMath::ipv6PrefixBounds($startBin, $prefixInt);
                    if ($bounds === null) {
                        continue;
                    }
                    $rawV6[] = $bounds[0].(~$bounds[1]).$cc;
                    $rawCount++;
                }

                if ($rawCount > $maxRawRecords) {
                    throw new RuntimeException('NRO delegated statistics record count exceeds safety limit.');
                }
            }
        } finally {
            fclose($reader);
        }

        $actualSha256 = strtolower(hash_final($hashCtx));
        if (! hash_equals($shaClean, $actualSha256)) {
            throw new RuntimeException('SHA-256 verification failed while reading NRO delegated statistics.');
        }

        $disjointV4 = $this->normalizeDisjoint($rawV4, 4);
        unset($rawV4);
        $disjointV6 = $this->normalizeDisjoint($rawV6, 16);
        unset($rawV6);

        $v4Count = count($disjointV4);
        $v6Count = count($disjointV6);

        $idV4Count = $this->countCountryRecords($disjointV4, 8, 'ID');
        $idV6Count = $this->countCountryRecords($disjointV6, 32, 'ID');

        if ($v4Count < $minV4 || $v6Count < $minV6) {
            throw new RuntimeException(sprintf(
                'Sanity guard rejected GeoIP build: found %d IPv4 and %d IPv6 records (minimum %d / %d).',
                $v4Count,
                $v6Count,
                $minV4,
                $minV6,
            ));
        }

        if ($minV4 >= self::DEFAULT_MIN_V4_RECORDS && $idV4Count === 0) {
            throw new RuntimeException('Sanity guard rejected GeoIP build: zero Indonesia (ID) IPv4 records found.');
        }

        $bodyHashCtx = hash_init('sha256');
        foreach ($disjointV4 as $record) {
            hash_update($bodyHashCtx, $record);
        }
        foreach ($disjointV6 as $record) {
            hash_update($bodyHashCtx, $record);
        }
        $bodyShaRaw = hash_final($bodyHashCtx, true);

        $timestamp = $syncedAt ?? time();
        $shaRaw = hex2bin($shaClean);
        if (! is_string($shaRaw) || strlen($shaRaw) !== 32 || strlen($bodyShaRaw) !== 32) {
            throw new RuntimeException('Failed to encode SHA-256 digests into binary header.');
        }

        $headerPrefix = self::MAGIC
            .pack('nnJNN', self::FORMAT_VERSION, 0, $timestamp, $v4Count, $v6Count)
            .$shaRaw
            .$bodyShaRaw;
        $crc = crc32($headerPrefix) & 0xFFFFFFFF;
        $header = $headerPrefix.pack('N', $crc);

        $directory = dirname($targetPath);
        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Failed to create GeoIP storage directory.');
        }

        $this->assertSafeStorageDirectory($directory);

        if (is_link($targetPath)) {
            throw new RuntimeException('GeoIP database target path must not be a symbolic link.');
        }

        $tmpPath = $targetPath.'.tmp.'.getmypid().'.'.bin2hex(random_bytes(8));
        $writer = @fopen($tmpPath, 'xb');
        if ($writer === false) {
            throw new RuntimeException('Failed to create temporary GeoIP binary file.');
        }

        try {
            $this->writeAll($writer, $header);
            foreach ($disjointV4 as $record) {
                $this->writeAll($writer, $record);
            }
            foreach ($disjointV6 as $record) {
                $this->writeAll($writer, $record);
            }
            fflush($writer);
            if (function_exists('fsync')) {
                @fsync($writer);
            }
            fclose($writer);
            $writer = null;

            if (DIRECTORY_SEPARATOR !== '\\') {
                @chmod($tmpPath, 0640);
            }

            $expectedBytes = self::HEADER_SIZE
                + ($v4Count * self::V4_RECORD_SIZE)
                + ($v6Count * self::V6_RECORD_SIZE);

            clearstatcache(true, $tmpPath);
            $actualBytes = @filesize($tmpPath);
            if ($actualBytes !== $expectedBytes || ! $this->verifyIntegrity($tmpPath)) {
                throw new RuntimeException('Compiled GeoIP binary failed post-write integrity verification.');
            }

            $this->atomicReplace($tmpPath, $targetPath);
            $tmpPath = '';

            return [
                'v4_count' => $v4Count,
                'v6_count' => $v6Count,
                'id_v4_count' => $idV4Count,
                'id_v6_count' => $idV6Count,
                'bytes' => $expectedBytes,
                'synced_at' => $timestamp,
            ];
        } finally {
            if (is_resource($writer)) {
                fclose($writer);
            }
            if ($tmpPath !== '' && is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    private function assertSafeStorageDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new RuntimeException('GeoIP storage directory must not be a symbolic link.');
        }

        if (! function_exists('app') || ! method_exists(app(), 'publicPath')) {
            return;
        }

        $dirReal = realpath($directory);
        $publicReal = realpath(app()->publicPath());
        if ($dirReal === false || $publicReal === false) {
            return;
        }

        $dirNorm = rtrim(str_replace('\\', '/', $dirReal), '/');
        $pubNorm = rtrim(str_replace('\\', '/', $publicReal), '/');
        if ($dirNorm === $pubNorm || str_starts_with($dirNorm.'/', $pubNorm.'/')) {
            throw new RuntimeException('GeoIP storage directory must not be located inside the public web root.');
        }
    }

    /**
     * Sweep-line normalization turning potentially overlapping [start][~end][cc] records into
     * strictly sorted, disjoint [start][end][cc] records where nested narrower ranges win and
     * adjacent same-country ranges merge. Passed by reference to avoid copy-on-write during sort.
     *
     * @param  list<string>  $packedRecords
     * @return list<string>
     */
    private function normalizeDisjoint(array &$packedRecords, int $addrLen): array
    {
        if ($packedRecords === []) {
            return [];
        }

        sort($packedRecords, SORT_STRING);

        /** @var list<array{end: string, cc: string}> $stack */
        $stack = [];
        $cursor = null;
        /** @var list<string> $output */
        $output = [];
        $ccOffset = $addrLen * 2;

        $emit = static function (?string $start, ?string $end, string $cc) use (&$output, $addrLen, $ccOffset): void {
            if ($start === null || $end === null || strcmp($start, $end) > 0) {
                return;
            }

            $count = count($output);
            if ($count > 0) {
                $last = $output[$count - 1];
                $lastCc = substr($last, $ccOffset, 2);
                if ($lastCc === $cc) {
                    $lastEnd = substr($last, $addrLen, $addrLen);
                    if (IpBinaryMath::addOne($lastEnd) === $start) {
                        $output[$count - 1] = substr($last, 0, $addrLen).$end.$cc;

                        return;
                    }
                }
            }

            $output[] = $start.$end.$cc;
        };

        foreach ($packedRecords as $packed) {
            $s = substr($packed, 0, $addrLen);
            $e = ~substr($packed, $addrLen, $addrLen);
            $cc = substr($packed, $ccOffset, 2);

            while ($stack !== []) {
                $top = $stack[count($stack) - 1];
                if (strcmp($top['end'], $s) >= 0) {
                    break;
                }

                if ($cursor !== null && strcmp($cursor, $top['end']) <= 0) {
                    $emit($cursor, $top['end'], $top['cc']);
                    $cursor = IpBinaryMath::addOne($top['end']);
                }
                array_pop($stack);
            }

            if ($stack !== []) {
                $top = $stack[count($stack) - 1];
                if ($cursor !== null && strcmp($cursor, $s) < 0) {
                    $beforeS = IpBinaryMath::subOne($s);
                    if ($beforeS !== null && strcmp($cursor, $beforeS) <= 0) {
                        $emit($cursor, $beforeS, $top['cc']);
                    }
                }
                $cursor = $s;
            } elseif ($cursor === null || strcmp($cursor, $s) < 0) {
                $cursor = $s;
            }

            while ($stack !== [] && strcmp($stack[count($stack) - 1]['end'], $e) <= 0) {
                array_pop($stack);
            }

            $stack[] = ['end' => $e, 'cc' => $cc];
        }

        while ($stack !== []) {
            $top = array_pop($stack);
            if ($cursor !== null && strcmp($cursor, $top['end']) <= 0) {
                $emit($cursor, $top['end'], $top['cc']);
                $cursor = IpBinaryMath::addOne($top['end']);
            }
        }

        return $output;
    }

    /**
     * @param  resource  $fp
     * @return array{
     *   version: int,
     *   synced_at: int,
     *   stale: bool,
     *   age_days: float,
     *   v4_count: int,
     *   v6_count: int,
     *   source_sha256: string,
     *   body_sha256: string,
     *   file_size: int
     * }|null
     */
    private function readValidatedHeader($fp): ?array
    {
        $stat = @fstat($fp);
        if (! is_array($stat) || ! isset($stat['size']) || $stat['size'] < self::HEADER_SIZE) {
            return null;
        }

        $fileSize = (int) $stat['size'];
        if (fseek($fp, 0, SEEK_SET) !== 0) {
            return null;
        }

        $header = fread($fp, self::HEADER_SIZE);
        if (! is_string($header) || strlen($header) !== self::HEADER_SIZE) {
            return null;
        }

        if (substr($header, 0, 8) !== self::MAGIC) {
            return null;
        }

        $prefix = substr($header, 0, 92);
        $crcUnpacked = unpack('Ncrc', substr($header, 92, 4));
        if (! is_array($crcUnpacked)) {
            return null;
        }

        $expectedCrc = crc32($prefix) & 0xFFFFFFFF;
        if ((int) $crcUnpacked['crc'] !== $expectedCrc) {
            return null;
        }

        $fields = unpack('nversion/nreserved/Jsynced_at/Nv4_count/Nv6_count', substr($header, 8, 20));
        if (! is_array($fields) || (int) $fields['version'] !== self::FORMAT_VERSION) {
            return null;
        }

        $v4Count = (int) $fields['v4_count'];
        $v6Count = (int) $fields['v6_count'];
        $expectedSize = self::HEADER_SIZE
            + ($v4Count * self::V4_RECORD_SIZE)
            + ($v6Count * self::V6_RECORD_SIZE);

        if ($fileSize !== $expectedSize) {
            return null;
        }

        $now = time();
        $syncedAt = (int) $fields['synced_at'];
        $futureSkew = $syncedAt > ($now + self::MAX_FUTURE_SKEW_SECONDS);
        $ageSeconds = max(0, $now - $syncedAt);
        $ageDays = round($ageSeconds / 86400, 2);
        $stale = $futureSkew || ($ageSeconds > ($this->staleAfterDays() * 86400));

        return [
            'version' => (int) $fields['version'],
            'synced_at' => $syncedAt,
            'stale' => $stale,
            'age_days' => $ageDays,
            'v4_count' => $v4Count,
            'v6_count' => $v6Count,
            'source_sha256' => bin2hex(substr($header, 28, 32)),
            'body_sha256' => bin2hex(substr($header, 60, 32)),
            'file_size' => $fileSize,
        ];
    }

    /**
     * @param  resource  $fp
     * @return array{ok: bool, country: ?string}
     */
    private function binarySearch($fp, int $tableOffset, int $count, int $recordSize, int $addrLen, string $targetBin): array
    {
        if ($count <= 0) {
            return ['ok' => true, 'country' => null];
        }

        $low = 0;
        $high = $count - 1;
        $ccOffset = $addrLen * 2;

        while ($low <= $high) {
            $mid = $low + intdiv($high - $low, 2);
            if (fseek($fp, $tableOffset + ($mid * $recordSize), SEEK_SET) !== 0) {
                return ['ok' => false, 'country' => null];
            }

            $record = fread($fp, $recordSize);
            if (! is_string($record) || strlen($record) !== $recordSize) {
                return ['ok' => false, 'country' => null];
            }

            $start = substr($record, 0, $addrLen);
            $end = substr($record, $addrLen, $addrLen);
            if (strcmp($start, $end) > 0) {
                return ['ok' => false, 'country' => null];
            }

            if (strcmp($targetBin, $start) < 0) {
                $high = $mid - 1;

                continue;
            }

            if (strcmp($targetBin, $end) > 0) {
                $low = $mid + 1;

                continue;
            }

            $cc = substr($record, $ccOffset, 2);
            if (preg_match('/\A[A-Z]{2}\z/', $cc) !== 1) {
                return ['ok' => false, 'country' => null];
            }

            return ['ok' => true, 'country' => $cc];
        }

        return ['ok' => true, 'country' => null];
    }

    /**
     * @param  list<string>  $records
     */
    private function countCountryRecords(array $records, int $ccOffset, string $country): int
    {
        $total = 0;
        foreach ($records as $record) {
            if (substr($record, $ccOffset, 2) === $country) {
                $total++;
            }
        }

        return $total;
    }

    /**
     * @param  resource  $handle
     */
    private function writeAll($handle, string $bytes): void
    {
        $total = strlen($bytes);
        $written = 0;
        while ($written < $total) {
            $chunk = fwrite($handle, $written === 0 ? $bytes : substr($bytes, $written));
            if ($chunk === false || $chunk === 0) {
                throw new RuntimeException('Failed while writing compiled GeoIP binary file.');
            }
            $written += $chunk;
        }
    }

    private function atomicReplace(string $tmpPath, string $targetPath): void
    {
        $backupPath = null;

        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (@rename($tmpPath, $targetPath)) {
                if ($backupPath !== null && is_file($backupPath)) {
                    @unlink($backupPath);
                }

                return;
            }

            // On Windows, rename() cannot overwrite an existing file: move the live file to a tracked
            // backup once, attempt swap, and restore the backup if all retries fail.
            if (DIRECTORY_SEPARATOR === '\\') {
                if ($backupPath === null && is_file($targetPath)) {
                    $candidateBackup = $targetPath.'.bak.'.getmypid().'.'.bin2hex(random_bytes(4));
                    if (@rename($targetPath, $candidateBackup)) {
                        $backupPath = $candidateBackup;
                    }
                }

                if ($backupPath !== null && @rename($tmpPath, $targetPath)) {
                    @unlink($backupPath);

                    return;
                }
            }

            usleep(20_000 * ($attempt + 1));
        }

        if ($backupPath !== null && is_file($backupPath) && ! is_file($targetPath)) {
            @rename($backupPath, $targetPath);
        }

        throw new RuntimeException('Failed to atomically replace compiled GeoIP database.');
    }
}
