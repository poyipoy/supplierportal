<?php

namespace Tests\Feature\Auth;

use App\Http\Requests\Auth\LoginRequest;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * What a server gets when its .env says nothing about these settings. phpunit.xml turns the
 * tarpit off for the suite, so the config file is loaded here without the injected values.
 */
class AuthHardeningDefaultsTest extends TestCase
{
    public function test_local_login_defences_are_on_by_default(): void
    {
        $login = $this->authSecurityDefaults()['login'];

        $this->assertTrue($login['tarpit']['enabled']);
        $this->assertGreaterThan(0, $login['tarpit']['delay_step_ms']);
        $this->assertLessThanOrEqual(2000, $login['tarpit']['max_delay_ms']);

        // Looser than detection, so an office behind one address is not blocked by a few typos.
        $this->assertSame(15, $login['distinct_email']['block_threshold']);
        $this->assertGreaterThan($login['distinct_email']['threshold'], $login['distinct_email']['block_threshold']);
    }

    public function test_remember_me_defaults_to_thirty_days_and_leaves_out_admin_and_finance(): void
    {
        $remember = $this->authSecurityDefaults()['remember'];

        $this->assertSame(30 * 24 * 60, $remember['lifetime_minutes']);
        $this->assertSame(['admin', 'finance'], $remember['disallowed_roles']);
    }

    public function test_env_example_lists_the_settings_the_application_reads(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));

        foreach ([
            'AUTH_TARPIT_ENABLED=true',
            'AUTH_DISTINCT_EMAIL_BLOCK_THRESHOLD=15',
            'AUTH_REMEMBER_LIFETIME_MINUTES=43200',
        ] as $line) {
            $this->assertMatchesRegularExpression('/^'.preg_quote($line, '/').'$/m', $example);
        }

        // config/hashing.php fixes verification on, so this variable no longer has an effect.
        $this->assertStringNotContainsString('HASH_VERIFY', $example);
        $this->assertTrue(config('hashing.bcrypt.verify'));
        $this->assertTrue(config('hashing.argon.verify'));
    }

    public function test_nothing_refers_to_the_removed_throttle_key_helper(): void
    {
        $this->assertFalse(method_exists(LoginRequest::class, 'throttleKey'));

        $references = [];
        foreach (Finder::create()->files()->in([app_path(), base_path('routes')])->name('*.php') as $file) {
            if (preg_match('/(?:->|::|function\s+)throttleKey\s*\(/', $file->getContents()) === 1) {
                $references[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $references);
    }

    /**
     * @return array<string, mixed>
     */
    private function authSecurityDefaults(): array
    {
        $keys = [
            'AUTH_TARPIT_ENABLED',
            'AUTH_DISTINCT_EMAIL_THRESHOLD',
            'AUTH_DISTINCT_EMAIL_BLOCK_THRESHOLD',
            'AUTH_REMEMBER_LIFETIME_MINUTES',
        ];
        [$env, $server] = [$_ENV, $_SERVER];
        $process = array_combine($keys, array_map('getenv', $keys));

        foreach ($keys as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }

        try {
            return require config_path('auth_security.php');
        } finally {
            [$_ENV, $_SERVER] = [$env, $server];
            foreach ($process as $key => $value) {
                if (is_string($value)) {
                    putenv("{$key}={$value}");
                }
            }
        }
    }
}
