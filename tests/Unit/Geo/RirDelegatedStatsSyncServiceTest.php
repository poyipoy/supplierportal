<?php

namespace Tests\Unit\Geo;

use App\Services\Geo\RirCountryDatabase;
use App\Services\Geo\RirDelegatedStatsSyncService;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class RirDelegatedStatsSyncServiceTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adasi-rir-sync-test-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    private function makeService(RirCountryDatabase $db, ?callable $dnsResolver = null): RirDelegatedStatsSyncService
    {
        return new RirDelegatedStatsSyncService(
            $db,
            $dnsResolver ?? static fn (string $host): array => ['193.0.6.139'],
        );
    }

    public function test_syncs_verifies_sha256_skips_unchanged_and_supports_force(): void
    {
        $statsBody = implode("\n", [
            '2.3|nro|20261224|3|19821213|20261223|+0000',
            'apnic|ID|ipv4|103.10.66.0|256|20200101|allocated|idnic',
            'arin|US|ipv4|8.8.8.0|256|20150101|allocated|arin',
            'apnic|ID|ipv6|2001:df0:40::|48|20200101|allocated|idnic',
        ])."\n";
        $sha = hash('sha256', $statsBody);

        $sourceUrl = 'https://ftp.ripe.net/pub/stats/ripencc/nro-stats/latest/nro-delegated-stats';
        $checksumUrl = 'https://ftp.ripe.net/pub/stats/ripencc/nro-stats/latest/nro-delegated-stats.sha256';
        $sourceFetches = 0;
        $checksumFormat = 'gnu';

        Http::fake(function (HttpClientRequest $request) use ($sourceUrl, $checksumUrl, $statsBody, $sha, &$sourceFetches, &$checksumFormat) {
            if ($request->url() === $checksumUrl) {
                $body = $checksumFormat === 'bsd'
                    ? "SHA256 (nro-delegated-stats) = {$sha}\n"
                    : "{$sha}  nro-delegated-stats\n";

                return Http::response($body, 200);
            }

            if ($request->url() === $sourceUrl) {
                $sourceFetches++;

                return Http::response($statsBody, 200);
            }

            return Http::response('', 404);
        });

        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'rir-country.bin';
        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);
        $service = $this->makeService($db);

        $first = $service->sync(
            sourceUrl: $sourceUrl,
            checksumUrl: $checksumUrl,
            force: false,
            minV4Records: 1,
            minV6Records: 1,
        );

        $this->assertSame('updated', $first['status']);
        $this->assertSame(1, $sourceFetches);
        $this->assertSame($sha, $first['source_sha256']);
        $this->assertTrue($db->verifyIntegrity());
        $this->assertSame('ID', $db->lookup('103.10.66.5')['country']);
        $this->assertSame('US', $db->lookup('8.8.8.8')['country']);

        // Second sync with same remote SHA-256 (BSD format) skips source download entirely
        $checksumFormat = 'bsd';
        $second = $service->sync(
            sourceUrl: $sourceUrl,
            checksumUrl: $checksumUrl,
            force: false,
            minV4Records: 1,
            minV6Records: 1,
        );
        $this->assertSame('unchanged', $second['status']);
        $this->assertSame(1, $sourceFetches);

        // --force re-downloads and recompiles even when SHA-256 matches
        $forced = $service->sync(
            sourceUrl: $sourceUrl,
            checksumUrl: $checksumUrl,
            force: true,
            minV4Records: 1,
            minV6Records: 1,
        );
        $this->assertSame('updated', $forced['status']);
        $this->assertSame(2, $sourceFetches);
    }

    public function test_checksum_mismatch_aborts_without_overwriting_existing_database_or_leaving_temp_files(): void
    {
        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'rir-country.bin';
        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);

        $seedFile = $this->tempDir.DIRECTORY_SEPARATOR.'seed';
        file_put_contents($seedFile, "apnic|ID|ipv4|103.10.66.0|256|20200101|allocated\napnic|ID|ipv6|2001:df0:40::|48|20200101|allocated\n");
        $db->compileFromStatsFile($seedFile, hash_file('sha256', $seedFile), $dbPath, minV4Records: 1, minV6Records: 1);
        @unlink($seedFile);

        $sourceUrl = 'https://ftp.ripe.net/pub/stats/ripencc/nro-stats/latest/nro-delegated-stats';
        $checksumUrl = 'https://ftp.ripe.net/pub/stats/ripencc/nro-stats/latest/nro-delegated-stats.sha256';
        $wrongSha = str_repeat('a', 64);

        Http::fake([
            $checksumUrl => Http::response("{$wrongSha}  nro-delegated-stats\n", 200),
            $sourceUrl => Http::response("apnic|SG|ipv4|103.10.66.0|256|20200101|allocated\n", 200),
        ]);

        $service = $this->makeService($db);

        try {
            $service->sync($sourceUrl, $checksumUrl, force: true, minV4Records: 1, minV6Records: 1);
            $this->fail('Expected RuntimeException on SHA-256 mismatch.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('SHA-256', $exception->getMessage());
        }

        $this->assertSame('ID', $db->lookup('103.10.66.1')['country']);
        $remainingFiles = array_values(array_diff(scandir($this->tempDir) ?: [], ['.', '..']));
        $this->assertSame(['rir-country.bin'], $remainingFiles);
    }

    public function test_rejects_non_https_empty_allowlist_unlisted_hosts_ip_literals_credentials_non_443_private_dns_and_oversized(): void
    {
        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'rir-country.bin';
        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);
        $service = $this->makeService($db);

        // Empty or invalid allowed_hosts MUST fail closed (never disable allowlist)
        foreach (['', ' , ', 'https://ftp.ripe.net'] as $badAllowlist) {
            config(['supplier_registration.geo.allowed_hosts' => $badAllowlist]);
            try {
                $service->sync('https://ftp.ripe.net/stats', 'https://ftp.ripe.net/stats.sha256');
                $this->fail('Expected RuntimeException when allowed_hosts is empty/invalid.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('allowed hosts', strtolower($exception->getMessage()));
            }
        }
        config(['supplier_registration.geo.allowed_hosts' => 'ftp.ripe.net,ftp.apnic.net']);

        foreach ([
            ['http://ftp.ripe.net/stats', 'https://ftp.ripe.net/stats.sha256', 'HTTPS'],
            ['https://evil.example/stats', 'https://evil.example/stats.sha256', 'allowlist'],
            ['https://[::1]/stats', 'https://[::1]/stats.sha256', 'IP literal'],
            ['https://2130706433/stats', 'https://2130706433/stats.sha256', 'IP literal'],
            ['https://0x7f000001/stats', 'https://0x7f000001/stats.sha256', 'IP literal'],
            ['https://user:pass@ftp.ripe.net/stats', 'https://ftp.ripe.net/stats.sha256', 'credentials'],
            ['https://ftp.ripe.net:8443/stats', 'https://ftp.ripe.net/stats.sha256', '443'],
            ['https://ftp.ripe.net/stats', 'https://ftp.apnic.net/stats.sha256', 'same host'],
        ] as [$src, $chk, $expectedFragment]) {
            try {
                $service->sync($src, $chk);
                $this->fail("Expected RuntimeException containing '{$expectedFragment}'.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString($expectedFragment, $exception->getMessage());
            }
        }

        // DNS resolving to private/metadata/special-use IP is blocked before HTTP call
        foreach (['169.254.169.254', '127.0.0.1', '192.0.2.1', '::1', '64:ff9b::103.10.66.1'] as $badIp) {
            $ssrfService = $this->makeService($db, static fn (string $host): array => [$badIp]);
            try {
                $ssrfService->sync('https://ftp.ripe.net/stats', 'https://ftp.ripe.net/stats.sha256');
                $this->fail("Expected RuntimeException when DNS resolves to {$badIp}.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('non-routable', strtolower($exception->getMessage()));
            }
        }

        $body = str_repeat("apnic|ID|ipv4|103.10.66.0|256|20200101|allocated\n", 20);
        $sha = hash('sha256', $body);
        Http::fake([
            'https://ftp.ripe.net/stats.sha256' => Http::response($sha, 200),
            'https://ftp.ripe.net/stats' => Http::response($body, 200),
        ]);

        try {
            $service->sync(
                'https://ftp.ripe.net/stats',
                'https://ftp.ripe.net/stats.sha256',
                maxSourceBytes: 128,
                minV4Records: 1,
                minV6Records: 1,
            );
            $this->fail('Expected RuntimeException for oversized response.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('size', strtolower($exception->getMessage()));
        }
    }

    public function test_resumes_multi_chunk_206_download_after_transient_connection_reset_with_zero_temp_leaks(): void
    {
        $part1 = "2.3|nro|20261224|3|19821213|20261223|+0000\n";
        $part2 = "apnic|ID|ipv4|103.10.66.0|256|20200101|allocated|idnic\n";
        $part3 = "arin|US|ipv4|8.8.8.0|256|20150101|allocated|arin\napnic|ID|ipv6|2001:df0:40::|48|20200101|allocated|idnic\n";
        $full = $part1.$part2.$part3;
        $sha = hash('sha256', $full);
        $totalLen = strlen($full);
        $offset1 = strlen($part1);
        $offset2 = $offset1 + strlen($part2);

        $sourceUrl = 'https://ftp.ripe.net/pub/stats/ripencc/nro-stats/latest/nro-delegated-stats';
        $checksumUrl = 'https://ftp.ripe.net/pub/stats/ripencc/nro-stats/latest/nro-delegated-stats.sha256';
        $sourceAttempts = 0;

        Http::fake(function (HttpClientRequest $request, array $options) use ($sourceUrl, $checksumUrl, $part1, $part2, $part3, $full, $sha, $offset1, $offset2, $totalLen, &$sourceAttempts) {
            if ($request->url() === $checksumUrl) {
                return Http::response("{$sha}  nro-delegated-stats\n", 200);
            }

            if ($request->url() === $sourceUrl) {
                $sourceAttempts++;
                if ($sourceAttempts === 1) {
                    if (isset($options['sink']) && is_string($options['sink'])) {
                        file_put_contents($options['sink'], $part1);
                    }
                    if (isset($options['on_headers']) && is_callable($options['on_headers'])) {
                        ($options['on_headers'])(new Psr7Response(200, ['ETag' => '"v1"']));
                    }

                    throw new ConnectionException('Simulated TCP reset mid-transfer');
                }

                $range = $request->header('Range')[0] ?? '';
                if ($range === "bytes={$offset1}-") {
                    return Http::response($part2, 206, [
                        'Content-Range' => sprintf('bytes %d-%d/%d', $offset1, $offset2 - 1, $totalLen),
                    ]);
                }

                if ($range === "bytes={$offset2}-") {
                    return Http::response($part3, 206, [
                        'Content-Range' => sprintf('bytes %d-%d/%d', $offset2, $totalLen - 1, $totalLen),
                    ]);
                }

                return Http::response($full, 200);
            }

            return Http::response('', 404);
        });

        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'rir-country.bin';
        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);
        $service = $this->makeService($db);

        $result = $service->sync(
            sourceUrl: $sourceUrl,
            checksumUrl: $checksumUrl,
            minV4Records: 1,
            minV6Records: 1,
        );

        $this->assertSame('updated', $result['status']);
        $this->assertSame(3, $sourceAttempts);
        $this->assertSame('ID', $db->lookup('103.10.66.10')['country']);
        $this->assertSame('US', $db->lookup('8.8.8.8')['country']);

        $remaining = array_values(array_diff(scandir($this->tempDir) ?: [], ['.', '..']));
        $this->assertSame(['rir-country.bin'], $remaining);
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
