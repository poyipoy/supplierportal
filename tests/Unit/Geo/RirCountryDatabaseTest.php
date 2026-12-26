<?php

namespace Tests\Unit\Geo;

use App\Services\Geo\RirCountryDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class RirCountryDatabaseTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adasi-rir-db-test-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_compiles_disjoint_ranges_merges_adjacent_and_resolves_nested_overlaps(): void
    {
        $stats = implode("\n", [
            '# NRO synthetic delegated stats',
            '2.3|nro|20261224|12|19821213|20261223|+0000',
            'nro|*|asn|*|1|summary',
            'nro|*|ipv4|*|7|summary',
            'nro|*|ipv6|*|3|summary',
            // Ignored rows: asn, available, reserved, ZZ
            'apnic|ID|asn|45700|1|20240101|allocated|opaque',
            'apnic|ID|ipv4|103.99.0.0|256|20240101|available|opaque',
            'apnic|ID|ipv4|103.98.0.0|256|20240101|reserved|opaque',
            'iana|ZZ|ipv4|103.97.0.0|256|20240101|allocated|opaque',
            // Two adjacent ID blocks that must merge into 1 record
            'apnic|ID|ipv4|103.10.66.0|256|20200101|allocated|idnic',
            'apnic|ID|ipv4|103.10.67.0|256|20200102|assigned|idnic',
            // Non-power-of-two count (768 = 3 x /24) for JP
            'apnic|JP|ipv4|13.112.0.0|768|20200101|allocated|jpnic',
            // Nested overlap: wider US /24 containing narrower ID /26 (.64-.127)
            'arin|US|ipv4|8.8.8.0|256|20150101|allocated|arin1',
            'apnic|ID|ipv4|8.8.8.64|64|20240101|assigned|idnic2',
            // IPv6 ID & nested overlap
            'apnic|ID|ipv6|2001:df0:40::|48|20200101|allocated|idnic',
            'arin|US|ipv6|2001:4860::|32|20180101|allocated|google',
            'apnic|ID|ipv6|2001:4860:4860::|48|20240101|assigned|id-sub',
        ])."\n";

        $statsFile = $this->tempDir.DIRECTORY_SEPARATOR.'nro-delegated-stats';
        file_put_contents($statsFile, $stats);
        $sha = hash_file('sha256', $statsFile);

        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'rir-country.bin';
        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);
        $syncedAt = time() - 3600;

        $summary = $db->compileFromStatsFile(
            $statsFile,
            $sha,
            $dbPath,
            syncedAt: $syncedAt,
            minV4Records: 1,
            minV6Records: 1,
        );

        // Merged 103.10.66-67 (1) + JP 13.112.0-2 (1) + split 8.8.8.{0-63 US, 64-127 ID, 128-255 US} (3) = 5 IPv4 records
        $this->assertSame(5, $summary['v4_count']);
        // 2001:df0:40::/48 (1) + split 2001:4860::/32 around 2001:4860:4860::/48 (3) = 4 IPv6 records
        $this->assertSame(4, $summary['v6_count']);

        // Boundary lookups on merged ID range
        $this->assertSame('not_found', $db->lookup('103.10.65.255')['status']);
        $this->assertSame('ID', $db->lookup('103.10.66.0')['country']);
        $this->assertSame('ID', $db->lookup('103.10.66.255')['country']);
        $this->assertSame('ID', $db->lookup('103.10.67.0')['country']);
        $this->assertSame('ID', $db->lookup('103.10.67.255')['country']);
        $this->assertSame('not_found', $db->lookup('103.10.68.0')['status']);

        // IPv4-mapped IPv6 hits IPv4 index
        $this->assertSame('ID', $db->lookup('::ffff:103.10.66.42')['country']);

        // Non-power-of-two JP range
        $this->assertSame('JP', $db->lookup('13.112.0.0')['country']);
        $this->assertSame('JP', $db->lookup('13.112.2.255')['country']);
        $this->assertSame('not_found', $db->lookup('13.112.3.0')['status']);

        // Nested IPv4 overlap: narrower ID wins in .64..127, US remains outside
        $this->assertSame('US', $db->lookup('8.8.8.0')['country']);
        $this->assertSame('US', $db->lookup('8.8.8.63')['country']);
        $this->assertSame('ID', $db->lookup('8.8.8.64')['country']);
        $this->assertSame('ID', $db->lookup('8.8.8.127')['country']);
        $this->assertSame('US', $db->lookup('8.8.8.128')['country']);
        $this->assertSame('US', $db->lookup('8.8.8.255')['country']);

        // IPv6 & nested IPv6 overlap
        $this->assertSame('ID', $db->lookup('2001:df0:40::1')['country']);
        $this->assertSame('US', $db->lookup('2001:4860:485f:ffff::1')['country']);
        $this->assertSame('ID', $db->lookup('2001:4860:4860::8888')['country']);
        $this->assertSame('US', $db->lookup('2001:4860:4861::1')['country']);

        // Ignored rows stay not_found
        $this->assertSame('not_found', $db->lookup('103.99.0.1')['status']);
        $this->assertSame('not_found', $db->lookup('103.98.0.1')['status']);
        $this->assertSame('not_found', $db->lookup('103.97.0.1')['status']);

        // Private & invalid bypass disk lookup
        $this->assertSame('private', $db->lookup('127.0.0.1')['status']);
        $this->assertSame('private', $db->lookup('100.64.0.1')['status']);
        $this->assertSame('invalid', $db->lookup('not-an-ip')['status']);

        // Metadata inspection & freshness
        $meta = $db->inspectMetadata();
        $this->assertNotNull($meta);
        $this->assertSame($sha, $meta['source_sha256']);
        $this->assertSame($syncedAt, $meta['synced_at']);
        $this->assertFalse($meta['stale']);
        $this->assertFalse($db->lookup('103.10.66.1')['stale']);
    }

    public function test_reports_stale_when_database_exceeds_max_age_while_still_serving_lookups(): void
    {
        $statsFile = $this->tempDir.DIRECTORY_SEPARATOR.'stats';
        file_put_contents($statsFile, "apnic|ID|ipv4|103.10.66.0|256|20200101|allocated\napnic|ID|ipv6|2001:df0:40::|48|20200101|allocated\n");
        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'rir-country.bin';
        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);

        $db->compileFromStatsFile(
            $statsFile,
            hash_file('sha256', $statsFile),
            $dbPath,
            syncedAt: time() - (15 * 86400),
            minV4Records: 1,
            minV6Records: 1,
        );

        $result = $db->lookup('103.10.66.10');
        $this->assertSame('found', $result['status']);
        $this->assertSame('ID', $result['country']);
        $this->assertTrue($result['stale']);
    }

    public function test_handles_missing_corrupt_or_truncated_database_as_unavailable(): void
    {
        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'missing.bin';
        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);
        $this->assertSame('unavailable', $db->lookup('103.10.66.1')['status']);
        $this->assertNull($db->inspectMetadata());

        // Bad magic
        file_put_contents($dbPath, str_repeat('X', 128));
        $this->assertSame('unavailable', $db->lookup('103.10.66.1')['status']);

        // Valid compile then corrupt CRC byte and truncated body
        $statsFile = $this->tempDir.DIRECTORY_SEPARATOR.'stats';
        file_put_contents($statsFile, "apnic|ID|ipv4|103.10.66.0|256|20200101|allocated\napnic|ID|ipv6|2001:df0:40::|48|20200101|allocated\n");
        $db->compileFromStatsFile($statsFile, hash_file('sha256', $statsFile), $dbPath, minV4Records: 1, minV6Records: 1);
        $validBytes = file_get_contents($dbPath);

        // Corrupt 1 byte in header
        $badHeader = $validBytes;
        $badHeader[15] = chr(ord($badHeader[15]) ^ 0xFF);
        file_put_contents($dbPath, $badHeader);
        $this->assertSame('unavailable', $db->lookup('103.10.66.1')['status']);

        // Truncate payload by 1 byte
        file_put_contents($dbPath, substr($validBytes, 0, strlen($validBytes) - 1));
        $this->assertSame('unavailable', $db->lookup('103.10.66.1')['status']);
    }

    public function test_sanity_guard_rejects_empty_upstream_file_without_overwriting_existing_database(): void
    {
        $validStats = $this->tempDir.DIRECTORY_SEPARATOR.'valid';
        file_put_contents($validStats, "apnic|ID|ipv4|103.10.66.0|256|20200101|allocated\napnic|ID|ipv6|2001:df0:40::|48|20200101|allocated\n");
        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'rir-country.bin';
        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);
        $db->compileFromStatsFile($validStats, hash_file('sha256', $validStats), $dbPath, minV4Records: 1, minV6Records: 1);

        $emptyStats = $this->tempDir.DIRECTORY_SEPARATOR.'empty';
        file_put_contents($emptyStats, "# empty file\n");

        try {
            $db->compileFromStatsFile($emptyStats, hash_file('sha256', $emptyStats), $dbPath);
            $this->fail('Expected RuntimeException for insufficient records.');
        } catch (RuntimeException) {
            // Expected
        }

        // Previous database remains intact
        $this->assertSame('ID', $db->lookup('103.10.66.1')['country']);
    }

    public function test_verify_integrity_detects_body_tampering_and_exact_1023_byte_eof_line_is_preserved(): void
    {
        $prefix = 'apnic|ID|ipv4|103.10.66.0|256|20200101|allocated|';
        // Construct exact 1023-byte line without trailing newline at EOF
        $exact1023Line = $prefix.str_repeat('a', 1023 - strlen($prefix));
        $this->assertSame(1023, strlen($exact1023Line));

        $statsFile = $this->tempDir.DIRECTORY_SEPARATOR.'eof1023';
        file_put_contents($statsFile, "apnic|ID|ipv6|2001:df0:40::|48|20200101|allocated\n".$exact1023Line);
        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'rir-country.bin';
        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);
        $db->compileFromStatsFile($statsFile, hash_file('sha256', $statsFile), $dbPath, minV4Records: 1, minV6Records: 1);

        $this->assertSame('ID', $db->lookup('103.10.66.10')['country']);
        $this->assertTrue($db->verifyIntegrity());

        // Tamper 1 byte inside the binary body (keeping file size and header CRC32 intact)
        $bytes = file_get_contents($dbPath);
        $bodyIndex = RirCountryDatabase::HEADER_SIZE + 8; // country byte of first IPv4 record
        $bytes[$bodyIndex] = chr(ord($bytes[$bodyIndex]) ^ 0xFF);
        file_put_contents($dbPath, $bytes);

        $this->assertFalse($db->verifyIntegrity());
        $this->assertSame('unavailable', $db->lookup('103.10.66.10')['status']);

        // Future synced_at (> 5 minutes skew) is treated as stale
        $db->compileFromStatsFile(
            $statsFile,
            hash_file('sha256', $statsFile),
            $dbPath,
            syncedAt: time() + 3600,
            minV4Records: 1,
            minV6Records: 1,
        );
        $this->assertTrue($db->lookup('103.10.66.10')['stale']);
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir.DIRECTORY_SEPARATOR.$entry;
            is_dir($full) ? $this->removeDirectory($full) : @unlink($full);
        }

        @rmdir($dir);
    }
}
