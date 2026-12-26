<?php

namespace App\Console\Commands;

use App\Services\Geo\RirDelegatedStatsSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncGeoIpDatabaseCommand extends Command
{
    protected $signature = 'geoip:sync
        {--force : Recompile even if the remote SHA-256 matches the local database}
        {--source= : Optional override source URL (disabled in production)}
        {--checksum= : Optional override checksum URL (disabled in production)}';

    protected $description = 'Download, SHA-256 verify, and compile official NRO Extended Delegated Statistics into the local binary GeoIP index.';

    public function handle(RirDelegatedStatsSyncService $syncService): int
    {
        $sourceOverride = $this->option('source');
        $checksumOverride = $this->option('checksum');

        $hasOverride = (is_string($sourceOverride) && trim($sourceOverride) !== '')
            || (is_string($checksumOverride) && trim($checksumOverride) !== '');

        if ($hasOverride && app()->isProduction()) {
            $this->error('Options --source and --checksum overrides are disabled in production.');

            return self::FAILURE;
        }

        try {
            $result = $syncService->sync(
                sourceUrl: is_string($sourceOverride) && trim($sourceOverride) !== '' ? trim($sourceOverride) : null,
                checksumUrl: is_string($checksumOverride) && trim($checksumOverride) !== '' ? trim($checksumOverride) : null,
                force: (bool) $this->option('force'),
            );
        } catch (Throwable $exception) {
            $safeReason = $this->sanitizeReason($exception->getMessage());
            Log::error('registration_geo_sync_failed', [
                'exception' => $exception::class,
                'reason' => $safeReason,
            ]);
            $this->error('GeoIP sync failed: '.$safeReason);

            return self::FAILURE;
        }

        $sizeKb = round($result['bytes'] / 1024, 1);
        $dbName = basename($result['database_path']);

        if ($result['status'] === 'unchanged') {
            $this->info(sprintf(
                'GeoIP database unchanged (v4=%d, v6=%d, size=%.1f KB, sha256=%s, file=%s).',
                $result['v4_count'],
                $result['v6_count'],
                $sizeKb,
                substr($result['source_sha256'], 0, 16).'...',
                $dbName,
            ));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'GeoIP database updated (v4=%d [ID=%d], v6=%d [ID=%d], size=%.1f KB, sha256=%s, file=%s).',
            $result['v4_count'],
            $result['id_v4_count'] ?? 0,
            $result['v6_count'],
            $result['id_v6_count'] ?? 0,
            $sizeKb,
            substr($result['source_sha256'], 0, 16).'...',
            $dbName,
        ));

        return self::SUCCESS;
    }

    private function sanitizeReason(string $message): string
    {
        $redacted = preg_replace('/[a-z][a-z0-9+.-]*:\/\/[^\s"\']+/i', '[url]', $message) ?? $message;
        $redacted = preg_replace('/(?:[A-Za-z]:\\\\|\/)(?:[^\r\n"\']*?[\/\\\\])[^\s"\']*/', '[path]', $redacted) ?? $redacted;
        $redacted = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', $redacted) ?? $redacted;
        $redacted = preg_replace('/\b(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}\b/i', '[ip]', $redacted) ?? $redacted;
        $redacted = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $redacted) ?? $redacted;

        return mb_substr(trim($redacted), 0, 220);
    }
}
