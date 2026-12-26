<?php

namespace App\Console\Commands;

use App\Services\Geo\IpBinaryMath;
use App\Services\Geo\RegistrationGeoGate;
use App\Services\Geo\RirCountryDatabase;
use Illuminate\Console\Command;

class CheckGeoIpCommand extends Command
{
    protected $signature = 'geoip:check
        {ip? : Optional IPv4/IPv6 address to test against the active registration geofence policy}';

    protected $description = 'Inspect local RIR GeoIP database health, verify body integrity, and test IP allow/deny decisions.';

    public function handle(RirCountryDatabase $database, RegistrationGeoGate $gate): int
    {
        $enabled = (bool) config('supplier_registration.geo.enabled', false);
        $allowedCountries = $gate->parseAllowedCountries(config('supplier_registration.geo.allowed_countries', 'ID'));
        $allowlistCidrs = IpBinaryMath::parseConfiguredCidrs(config('supplier_registration.geo.allowlist_cidrs', ''));
        $failOpen = (bool) config('supplier_registration.geo.fail_open', true);

        $this->line(sprintf(
            'Config: enabled=%s, allowed_countries=[%s], allowlist_cidrs=%d, fail_open=%s',
            $enabled ? 'true' : 'false',
            implode(',', $allowedCountries),
            count($allowlistCidrs),
            $failOpen ? 'true' : 'false',
        ));

        if ($allowedCountries === []) {
            $this->warn('Warning: allowed_countries is empty or contains no valid ISO-3166 alpha-2 codes.');
        }

        $healthy = true;
        $meta = $database->inspectMetadata();
        if ($meta === null) {
            $healthy = false;
            $this->warn('Database: UNAVAILABLE (missing or corrupt file '.basename($database->databasePath()).')');
        } elseif (! $database->verifyIntegrity()) {
            $healthy = false;
            $this->error('Database: CORRUPT (body SHA-256 integrity check failed for '.basename($database->databasePath()).')');
        } else {
            $this->info(sprintf(
                'Database: OK (file=%s, v4=%d, v6=%d, size=%.1f KB, synced_at=%s, age_days=%.2f, stale=%s, sha256=%s)',
                basename($database->databasePath()),
                $meta['v4_count'],
                $meta['v6_count'],
                round($meta['file_size'] / 1024, 1),
                gmdate('Y-m-d\TH:i:s\Z', $meta['synced_at']),
                $meta['age_days'],
                $meta['stale'] ? 'true' : 'false',
                substr($meta['source_sha256'], 0, 16).'...',
            ));
        }

        $ip = $this->argument('ip');
        if (is_string($ip) && trim($ip) !== '') {
            $ipTrimmed = preg_replace('/[\x00-\x1F\x7F]/', '', trim($ip)) ?? trim($ip);
            $evaluation = $gate->evaluateIp($ipTrimmed, emitWarnings: false);
            $lookupStatus = $evaluation['lookup_status'];
            $country = $evaluation['country'];

            if ($lookupStatus === null) {
                $lookup = $database->lookup($ipTrimmed);
                $lookupStatus = $lookup['status'];
                $country = $lookup['country'];
            }

            $this->line(sprintf(
                'Check [%s]: lookup_status=%s, country=%s, reason=%s, decision=%s',
                $ipTrimmed,
                $lookupStatus,
                $country ?? 'N/A',
                $evaluation['reason'],
                $evaluation['allowed'] ? 'ALLOW' : 'DENY',
            ));
        }

        return $healthy ? self::SUCCESS : self::FAILURE;
    }
}
