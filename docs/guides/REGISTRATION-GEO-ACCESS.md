# Public Supplier Registration Country Geofencing (Zero Third-Party)

This guide explains how to operate the country-zone restriction for public Local Supplier registration (`/supplier/register`) and registration status tracking (`/supplier/registration/*`).

## 1. Architecture Summary

- **Zero external packages, zero API keys, zero runtime network calls.**
- Source data: official public **NRO Extended Delegated Statistics** (all 5 Regional Internet Registries: APNIC/IDNIC, RIPE NCC, ARIN, LACNIC, AFRINIC) hosted over HTTPS at RIPE NCC (`nro-delegated-stats` + `.sha256`).
- `php artisan geoip:sync` verifies the SHA-256 checksum on the exact streaming descriptor, pins resolved public DNS IPs (`CURLOPT_RESOLVE`, blocking private/special-use/RFC 6890 ranges), supports automatic HTTP Range (`206 Partial Content`) resume, normalizes overlapping IPv4/IPv6 ranges into strictly disjoint sorted intervals, and atomically writes a v2 binary index (`body_sha256` + header `CRC32`) to `storage/app/private/geoip/rir-country.bin` (~3.7 MB).
- At runtime, `RirCountryDatabase::lookup()` runs constant-memory `fseek`/`fread` binary search (< 4 KB RAM per request).
- **Enforcement:**
  - `/login` and `/oauth/authorize` (guest SSO login) omit `.auth-registration-actions` completely when disallowed.
  - All 11 routes in the public registration & tracking group return stealth **`404 Not Found`** via `registration.geo` (`EnforceRegistrationGeoAccess`), prioritized before `EncryptCookies`, `StartSession`, `ValidateCsrfToken`, and `ThrottleRequests`. With global `AddSecurityHeaders`, geo-blocked 404s have byte-for-byte identical body length, zero cookies, and identical security headers to fallback 404s across `GET`, `POST`, `HEAD`, `OPTIONS`, `DELETE`, and legacy paths.
  - Guest locale switching (`/locale/{locale}`) without `return_to` (or with `return_to` pointing to `/supplier/register*` or `/supplier/registration*`) redirects disallowed guests to `login`.
  - Internal reviewer routes (`supplier-registrations.*`) are **not** restricted.

## 2. Production Activation (cPanel)

The feature ships **disabled by default** (`SUPPLIER_REGISTRATION_GEO_ENABLED=false`). Follow this exact order:

1. Build the initial local binary database (requires outbound HTTPS to `ftp.ripe.net` from CLI):
   ```sh
   <PHP_BINARY> artisan geoip:sync
   ```
2. Verify database health and sample IP decisions before enabling:
   ```sh
   <PHP_BINARY> artisan geoip:check
   <PHP_BINARY> artisan geoip:check 103.10.66.1
   <PHP_BINARY> artisan geoip:check 8.8.8.8
   ```
   Confirm `Database: OK`, `country=ID` for Indonesian IP, and `country=US` for `8.8.8.8`.
3. Update `.env` on the server:
   ```dotenv
   SUPPLIER_REGISTRATION_GEO_ENABLED=true
   SUPPLIER_REGISTRATION_GEO_COUNTRIES=ID
   SUPPLIER_REGISTRATION_GEO_ALLOWLIST_CIDRS=
   SUPPLIER_REGISTRATION_GEO_FAIL_OPEN=true
   SUPPLIER_REGISTRATION_GEO_STALE_DAYS=14
   ```
4. Rebuild cached config and re-verify:
   ```sh
   <PHP_BINARY> artisan config:cache
   <PHP_BINARY> artisan geoip:check 8.8.8.8
   ```
   Expected output includes `decision=DENY`.

## 3. Scheduled Updates

`routes/console.php` schedules `geoip:sync` every **Wednesday and Saturday at 03:00 WIB** (`Asia/Jakarta`) via the existing `artisan schedule:run` cPanel cron job whenever `SUPPLIER_REGISTRATION_GEO_ENABLED=true`. On shared hosts where PHP disables `proc_open`, `App\Support\Console\ProcessSafeSchedule` automatically executes scheduled Artisan commands in-process (running fast due tasks before `geoip:sync`) without requiring separate cron entries. If the remote SHA-256 matches the local database header, `geoip:sync` exits immediately as `unchanged` without re-downloading the full stats file.

## 4. Emergency Bypass & Proxy Discipline

- **Supplier behind foreign corporate VPN / leased foreign IP block:** Add their explicit IP or CIDR to `SUPPLIER_REGISTRATION_GEO_ALLOWLIST_CIDRS` (comma-separated, wildcards and `/0` rejected), then run `<PHP_BINARY> artisan config:cache`.
- **Adding another allowed country:** Update `SUPPLIER_REGISTRATION_GEO_COUNTRIES=ID,SG` and run `<PHP_BINARY> artisan config:cache`. No re-sync is required because `rir-country.bin` indexes all countries.
- **`TRUSTED_PROXIES`:** Leave `TRUSTED_PROXIES` empty on direct cPanel HTTPS so spoofed `X-Forwarded-For` headers are ignored. If a reverse proxy is added later, list only its explicit IP/CIDR ranges (never `*`).

## 5. Failure Mode & Monitoring

- Missing/corrupt `rir-country.bin` or unresolved public IP: under `SUPPLIER_REGISTRATION_GEO_FAIL_OPEN=true` (recommended), access is allowed and a rate-limited `WARNING` (`registration_geo_database_unavailable` / `registration_geo_country_unresolved`, max once per hour, no raw IP) is written to `storage/logs/laravel.log`.
- Database older than `SUPPLIER_REGISTRATION_GEO_STALE_DAYS`: lookups continue normally and a rate-limited `WARNING` (`registration_geo_database_stale`) is logged.
- Per-request blocks for foreign IPs are **not** logged to keep logs clean.

## 6. Instant Rollback

Set `SUPPLIER_REGISTRATION_GEO_ENABLED=false` in `.env` and run:
```sh
<PHP_BINARY> artisan config:cache
```
No database migration or file deletion is required.
