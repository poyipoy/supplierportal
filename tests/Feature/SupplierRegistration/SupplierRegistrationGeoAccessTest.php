<?php

namespace Tests\Feature\SupplierRegistration;

use App\Http\Middleware\TrustProxies;
use App\Models\Supplier;
use App\Models\SupplierMasterDocument;
use App\Models\SupplierRegistrationAccess;
use App\Models\SupplierRegistrationAttempt;
use App\Models\User;
use App\Services\Geo\RirCountryDatabase;
use App\Services\Geo\RirDelegatedStatsSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Tests\TestCase;

class SupplierRegistrationGeoAccessTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adasi-geo-feature-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);

        config([
            'supplier_registration.geo.storage_path' => $this->tempDir,
            'supplier_registration.geo.allowed_countries' => 'ID',
            'supplier_registration.geo.allowlist_cidrs' => '',
            'supplier_registration.geo.fail_open' => true,
            'supplier_registration.geo.stale_after_days' => 14,
        ]);

        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    private function seedBinaryDatabase(?int $syncedAt = null): string
    {
        $stats = implode("\n", [
            '2.3|nro|20261224|5|19821213|20261223|+0000',
            'apnic|ID|ipv4|103.10.66.0|256|20200101|allocated|idnic',
            'arin|US|ipv4|8.8.8.0|256|20150101|allocated|arin',
            'apnic|JP|ipv4|13.112.0.0|256|20180101|allocated|jpnic',
            'apnic|ID|ipv6|2001:df0:40::|48|20200101|allocated|idnic',
            'arin|US|ipv6|2001:4860:4860::|48|20180101|allocated|google',
        ])."\n";

        $statsFile = $this->tempDir.DIRECTORY_SEPARATOR.'stats.txt';
        file_put_contents($statsFile, $stats);
        $dbPath = $this->tempDir.DIRECTORY_SEPARATOR.'rir-country.bin';

        $db = new RirCountryDatabase($dbPath, staleAfterDays: 14);
        $db->compileFromStatsFile(
            $statsFile,
            hash_file('sha256', $statsFile),
            $dbPath,
            syncedAt: $syncedAt ?? time(),
            minV4Records: 1,
            minV6Records: 1,
        );
        @unlink($statsFile);

        return $dbPath;
    }

    public function test_feature_flag_off_keeps_registration_and_tracking_accessible_for_foreign_ips(): void
    {
        $this->seedBinaryDatabase();
        config(['supplier_registration.geo.enabled' => false]);

        $login = $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get(route('login'));
        $login->assertOk();
        $login->assertSee('auth-registration-actions', false);
        $login->assertSee(route('supplier.register'), false);
        $login->assertSee(route('supplier.registration.access-form'), false);

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get(route('supplier.register'))
            ->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get(route('supplier.registration.access-form'))
            ->assertOk();
    }

    public function test_indonesian_ipv4_ipv6_and_mapped_ipv4_can_view_login_links_and_access_registration(): void
    {
        $this->seedBinaryDatabase();
        config(['supplier_registration.geo.enabled' => true]);

        foreach (['103.10.66.10', '2001:df0:40::10', '::ffff:103.10.66.10'] as $ip) {
            $login = $this->withServerVariables(['REMOTE_ADDR' => $ip])->get(route('login'));
            $login->assertOk();
            $login->assertSee('auth-registration-actions', false);
            $login->assertSee(route('supplier.register'), false);
            $login->assertSee(route('supplier.registration.access-form'), false);

            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->get(route('supplier.register'))
                ->assertOk();

            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->get(route('supplier.registration.access-form'))
                ->assertOk();
        }
    }

    public function test_foreign_ip_sees_clean_login_without_registration_links_and_gets_404_on_all_public_registration_and_tracking_routes(): void
    {
        $this->seedBinaryDatabase();
        config(['supplier_registration.geo.enabled' => true]);
        Storage::fake('private');

        // Login renders cleanly with no-store and zero trace of registration/track links
        foreach (['8.8.8.8', '13.112.0.5', '2001:4860:4860::8888'] as $foreignIp) {
            $login = $this->withServerVariables(['REMOTE_ADDR' => $foreignIp])->get(route('login'));
            $login->assertOk();
            $this->assertStringContainsString('no-store', strtolower((string) $login->headers->get('Cache-Control')));
            $login->assertDontSee('auth-registration-actions', false);
            $login->assertDontSee('/supplier/register', false);
            $login->assertDontSee('/supplier/registration/access', false);
        }

        // Create an active registration session & document to prove even in-progress sessions are blocked with 404
        $applicant = User::factory()->create([
            'role' => 'supplier',
            'is_active' => false,
            'account_status' => 'REVISION',
        ]);
        $supplier = Supplier::create([
            'user_id' => $applicant->id,
            'company_name' => 'PT Uji Geo',
            'address' => 'Cikarang',
            'phone' => '021123456',
            'pic_name' => 'Budi',
            'pic_email' => 'budi@uji.test',
            'pic_phone' => '0812345678',
            'nib' => '1234567890123',
            'npwp' => '01.234.567.8-412.000',
            'is_pkp' => true,
        ]);
        $attempt = SupplierRegistrationAttempt::create([
            'user_id' => $applicant->id,
            'attempt_number' => 1,
            'status' => 'REVISION',
            'submitted_at' => now(),
            'submission_snapshot' => [],
            'submission_checksum' => hash('sha256', '[]'),
        ]);
        $access = SupplierRegistrationAccess::create([
            'user_id' => $applicant->id,
            'registration_reference' => 'REG-GEO-0001',
            'token_hash' => hash('sha256', 'secret-key'),
            'issued_at' => now(),
            'expires_at' => now()->addDays(30),
        ]);
        Storage::disk('private')->put('supplier-docs/nib.pdf', '%PDF-1.4 dummy');
        $document = SupplierMasterDocument::create([
            'supplier_id' => $applicant->id,
            'document_type' => SupplierMasterDocument::TYPE_NIB,
            'file_path' => 'supplier-docs/nib.pdf',
            'original_filename' => 'nib.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 14,
            'uploaded_by' => $applicant->id,
        ]);

        $sessionData = [
            'registration_user_id' => $applicant->id,
            'registration_access_id' => $access->id,
            'registration_cycle_reference' => $access->registration_reference,
        ];

        // Sanity check: the same active registration session works from an Indonesian IP
        $this->withServerVariables(['REMOTE_ADDR' => '103.10.66.10'])
            ->withSession($sessionData)
            ->get(route('supplier.registration.status'))
            ->assertOk();

        $foreign = ['REMOTE_ADDR' => '8.8.8.8'];

        $this->withServerVariables($foreign)->get(route('supplier.register'))->assertNotFound();
        $this->withServerVariables($foreign)->post(route('supplier.register.store'), [])->assertNotFound();
        $this->withServerVariables($foreign)->get(route('supplier.registration.access-form'))->assertNotFound();
        $this->withServerVariables($foreign)->post(route('supplier.registration.access'), [])->assertNotFound();
        $this->withServerVariables($foreign)->post(route('supplier.registration.access.credentials'), [])->assertNotFound();
        $this->withServerVariables($foreign)->post(route('supplier.registration.logout'), [])->assertNotFound();
        $this->withServerVariables($foreign)->get(route('supplier.registration.success'))->assertNotFound();

        $this->withServerVariables($foreign)->withSession($sessionData)->get(route('supplier.registration.status'))->assertNotFound();
        $this->withServerVariables($foreign)->withSession($sessionData)->get(route('supplier.registration.edit'))->assertNotFound();
        $this->withServerVariables($foreign)->withSession($sessionData)->post(route('supplier.registration.resubmit'), [])->assertNotFound();
        $this->withServerVariables($foreign)->withSession($sessionData)->get(route('supplier.registration.document.download', $document))->assertNotFound();

        // Stealth 404 also holds for OPTIONS, unsupported HTTP verbs (DELETE), tokenless POSTs,
        // and carries identical security headers to fallback 404s on genuinely nonexistent routes.
        $geoBlocked404 = $this->withServerVariables($foreign)->get(route('supplier.register'))->assertNotFound();
        $fallback404 = $this->withServerVariables($foreign)->get('/definitely-nonexistent-geo-control-path')->assertNotFound();
        $this->assertSame($fallback404->headers->get('X-Content-Type-Options'), $geoBlocked404->headers->get('X-Content-Type-Options'));
        $this->assertSame($fallback404->headers->get('X-Frame-Options'), $geoBlocked404->headers->get('X-Frame-Options'));
        $this->assertNotNull($fallback404->headers->get('Content-Security-Policy'));
        $this->assertNotNull($geoBlocked404->headers->get('Content-Security-Policy'));

        $this->withServerVariables($foreign)->options('/supplier/register')->assertNotFound();
        $this->withServerVariables($foreign)->delete('/supplier/register')->assertNotFound();
        $this->withServerVariables($foreign)->call('POST', '/supplier/register')->assertNotFound();
    }

    public function test_empty_allowed_countries_warns_and_respects_fail_open_and_trust_proxies_rejects_zero_and_mapped_prefixes(): void
    {
        $this->seedBinaryDatabase();
        config([
            'supplier_registration.geo.enabled' => true,
            'supplier_registration.geo.allowed_countries' => '',
            'supplier_registration.geo.fail_open' => true,
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'registration_geo_allowed_countries_empty'));

        $this->withServerVariables(['REMOTE_ADDR' => '103.10.66.10'])
            ->get(route('supplier.register'))
            ->assertOk();

        $this->assertSame(
            ['10.0.0.0/24', '::ffff:10.0.0.0/120'],
            TrustProxies::parseConfiguredProxies('0.0.0.0/0, ::/0, ::ffff:0:0/96, ::ffff:10.0.0.1/24, 10.0.0.0/024, 10.0.0.0/24, ::ffff:10.0.0.0/120'),
        );
    }

    public function test_sso_authorize_login_view_also_hides_registration_links_for_foreign_ips(): void
    {
        $this->seedBinaryDatabase();
        config([
            'supplier_registration.geo.enabled' => true,
            'sso.enabled' => true,
        ]);

        $redirectUri = route('sso.callback');
        $client = Client::create([
            'name' => 'ADASI SSO Test',
            'secret' => null,
            'redirect_uris' => [$redirectUri],
            'grant_types' => ['authorization_code'],
            'revoked' => false,
        ]);
        config(['sso.client_id' => $client->getKey()]);

        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $query = http_build_query([
            'client_id' => $client->getKey(),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => '',
            'state' => Str::random(32),
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        $foreignResponse = $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get('/oauth/authorize?'.$query);
        $foreignResponse->assertOk();
        $foreignResponse->assertDontSee('auth-registration-actions', false);

        $localResponse = $this->withServerVariables(['REMOTE_ADDR' => '103.10.66.10'])
            ->get('/oauth/authorize?'.$query);
        $localResponse->assertOk();
        $localResponse->assertSee('auth-registration-actions', false);
    }

    public function test_geo_middleware_runs_before_throttle_so_foreign_ips_never_receive_429_or_leak_registration_context(): void
    {
        $this->seedBinaryDatabase();
        config(['supplier_registration.geo.enabled' => true]);

        for ($i = 0; $i < 12; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
                ->post(route('supplier.register.store'), [])
                ->assertNotFound();

            $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
                ->post(route('supplier.registration.access.credentials'), [])
                ->assertNotFound();
        }
    }

    public function test_spoofed_forwarded_headers_do_not_bypass_geofence_when_trusted_proxies_is_empty(): void
    {
        $this->seedBinaryDatabase();
        config([
            'supplier_registration.geo.enabled' => true,
            'auth_security.trusted_proxies' => '',
        ]);

        $spoofHeaders = [
            'X-Forwarded-For' => '103.10.66.10',
            'CF-Connecting-IP' => '103.10.66.10',
            'X-Real-IP' => '103.10.66.10',
        ];

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->withHeaders($spoofHeaders)
            ->get(route('login'))
            ->assertOk()
            ->assertDontSee('auth-registration-actions', false);

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->withHeaders($spoofHeaders)
            ->get(route('supplier.register'))
            ->assertNotFound();
    }

    public function test_emergency_allowlist_cidrs_and_multi_country_config_work_without_resync(): void
    {
        $this->seedBinaryDatabase();
        config([
            'supplier_registration.geo.enabled' => true,
            'supplier_registration.geo.allowlist_cidrs' => '8.8.8.0/24',
            'supplier_registration.geo.allowed_countries' => 'ID,JP',
        ]);

        // US IP allowed via emergency CIDR allowlist
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get(route('supplier.register'))
            ->assertOk();

        // JP IP allowed dynamically by config without recompiling DB
        $this->withServerVariables(['REMOTE_ADDR' => '13.112.0.5'])
            ->get(route('supplier.register'))
            ->assertOk();

        // Unlisted foreign IP still blocked
        $this->withServerVariables(['REMOTE_ADDR' => '2001:4860:4860::8888'])
            ->get(route('supplier.register'))
            ->assertNotFound();
    }

    public function test_private_ip_is_allowed_quietly_in_non_prod_and_warns_once_in_production_under_fail_open(): void
    {
        $this->seedBinaryDatabase();
        config([
            'supplier_registration.geo.enabled' => true,
            'supplier_registration.geo.fail_open' => true,
        ]);

        Log::shouldReceive('warning')->never();

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->get(route('supplier.register'))
            ->assertOk();

        // In production, private REMOTE_ADDR fail-open emits a rate-limited warning so proxy misconfig is never silent
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'registration_geo_private_ip_fail_open'));

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get(route('supplier.register'))->assertOk();
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])->get(route('supplier.register'))->assertOk();
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_missing_database_fails_open_with_rate_limited_warning_or_fails_closed_when_configured(): void
    {
        config([
            'supplier_registration.geo.enabled' => true,
            'supplier_registration.geo.fail_open' => true,
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                $encoded = json_encode($context);

                return str_contains($message, 'registration_geo_database_unavailable')
                    && ! str_contains((string) $encoded, '8.8.8.8');
            });

        // Multiple requests only trigger 1 rate-limited warning
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get(route('supplier.register'))->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get(route('supplier.register'))->assertOk();

        // Flip to fail-closed -> returns 404 and hides login links
        config(['supplier_registration.geo.fail_open' => false]);
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get(route('supplier.register'))->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get(route('login'))->assertDontSee('auth-registration-actions', false);
    }

    public function test_stale_database_still_enforces_geofence_and_logs_rate_limited_warning(): void
    {
        $this->seedBinaryDatabase(syncedAt: time() - (20 * 86400));
        config([
            'supplier_registration.geo.enabled' => true,
            'supplier_registration.geo.stale_after_days' => 14,
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'registration_geo_database_stale'));

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get(route('supplier.register'))->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '103.10.66.10'])->get(route('supplier.register'))->assertOk();
    }

    public function test_locale_switch_redirects_foreign_guest_to_login_instead_of_register(): void
    {
        $this->seedBinaryDatabase();
        config(['supplier_registration.geo.enabled' => true]);

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get(route('locale.switch', ['locale' => 'en']))
            ->assertRedirect(route('login'));

        // Even explicit return_to=/supplier/register for a foreign guest redirects to login
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get(route('locale.switch', ['locale' => 'en', 'return_to' => '/supplier/register']))
            ->assertRedirect(route('login'));

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get(route('locale.switch', ['locale' => 'en', 'return_to' => '/supplier/registration/access']))
            ->assertRedirect(route('login'));

        $this->withServerVariables(['REMOTE_ADDR' => '103.10.66.10'])
            ->get(route('locale.switch', ['locale' => 'id']))
            ->assertRedirect(route('supplier.register'));
    }

    public function test_internal_reviewer_routes_remain_accessible_from_foreign_ip(): void
    {
        $this->seedBinaryDatabase();
        config(['supplier_registration.geo.enabled' => true]);

        $purchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => 'ACTIVE',
        ]);

        $this->actingAs($purchasing)
            ->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->get(route('supplier-registrations.index'))
            ->assertOk();
    }

    public function test_artisan_geoip_sync_and_check_commands_work_and_block_source_override_in_production(): void
    {
        $stats = implode("\n", [
            '2.3|nro|20261224|3|19821213|20261223|+0000',
            'apnic|ID|ipv4|103.10.66.0|256|20200101|allocated|idnic',
            'arin|US|ipv4|8.8.8.0|256|20150101|allocated|arin',
            'apnic|ID|ipv6|2001:df0:40::|48|20200101|allocated|idnic',
        ])."\n";
        $sha = hash('sha256', $stats);

        config([
            'supplier_registration.geo.enabled' => true,
            'supplier_registration.geo.min_v4_records' => 1,
            'supplier_registration.geo.min_v6_records' => 1,
        ]);

        $this->app->bind(RirDelegatedStatsSyncService::class, function ($app) {
            return new RirDelegatedStatsSyncService(
                $app->make(RirCountryDatabase::class),
                static fn (string $host): array => ['193.0.6.139'],
            );
        });

        // Missing DB returns exit FAILURE on geoip:check
        $this->artisan('geoip:check')
            ->expectsOutputToContain('Database: UNAVAILABLE')
            ->assertFailed();

        Http::fake([
            config('supplier_registration.geo.checksum_url') => Http::response("{$sha}  nro-delegated-stats\n", 200),
            config('supplier_registration.geo.source_url') => Http::response($stats, 200),
        ]);

        $this->artisan('geoip:sync')->assertSuccessful();

        $this->artisan('geoip:check')
            ->expectsOutputToContain('rir-country.bin')
            ->assertSuccessful();

        $this->artisan('geoip:check', ['ip' => '103.10.66.10'])
            ->expectsOutputToContain('country=ID, reason=country_allowed, decision=ALLOW')
            ->assertSuccessful();

        $this->artisan('geoip:check', ['ip' => '8.8.8.8'])
            ->expectsOutputToContain('country=US, reason=country_denied, decision=DENY')
            ->assertSuccessful();

        // Even when feature flag is OFF, geoip:check still displays resolved country for pre-activation checks
        config(['supplier_registration.geo.enabled' => false]);
        $this->artisan('geoip:check', ['ip' => '103.10.66.10'])
            ->expectsOutputToContain('country=ID, reason=disabled, decision=ALLOW')
            ->assertSuccessful();
        config(['supplier_registration.geo.enabled' => true]);

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->artisan('geoip:sync', ['--source' => 'https://example.test/custom'])
                ->expectsOutputToContain('disabled in production')
                ->assertFailed();
        } finally {
            $this->app['env'] = $originalEnv;
        }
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
