<?php

namespace Tests\Unit\Deployment;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class ApplyReleaseScriptTest extends TestCase
{
    private Filesystem $files;

    private string $home;

    private string $shell;

    protected function setUp(): void
    {
        parent::setUp();

        // On Windows a bare "bash" can be WSL, which does not see these paths.
        $shell = PHP_OS_FAMILY === 'Windows'
            ? (is_file('C:/Program Files/Git/bin/sh.exe') ? 'C:/Program Files/Git/bin/sh.exe' : null)
            : (new ExecutableFinder)->find('sh');
        if ($shell === null) {
            $this->markTestSkipped('No POSIX shell is available.');
        }

        $this->shell = $shell;
        $this->files = new Filesystem;
        $this->home = str_replace('\\', '/', sys_get_temp_dir()).'/adasi-apply-release-'.bin2hex(random_bytes(6));
        $this->writeInstalledVersion();
    }

    protected function tearDown(): void
    {
        if (isset($this->files)) {
            $this->files->deleteDirectory($this->home);
        }
        parent::tearDown();
    }

    public function test_release_replaces_code_and_vendor_and_keeps_old_hashed_assets(): void
    {
        $release = $this->writeRelease('new');

        $process = $this->apply($release);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('new', $this->read('portal/app/version.txt'));
        $this->assertSame('new', $this->read('portal/vendor/version.txt'));
        $this->assertFileDoesNotExist($this->home.'/portal/resources/removed.blade.php');
        $this->assertSame('old', $this->read('web/build/assets/app-old.js'));
        $this->assertSame('new', $this->read('web/build/assets/app-new.js'));
        $this->assertSame('{"v":"new"}', $this->read('web/build/manifest.json'));
        $this->assertSame('SECRET=1', $this->read('portal/.env'));
        $this->assertSame('cpanel php handler', $this->read('web/.htaccess'));
        $this->assertFileDoesNotExist($this->home.'/portal/bootstrap/cache/packages.php');

        $artisan = $this->read('artisan.log');
        $this->assertStringContainsString('package:discover', $artisan);
        $this->assertStringContainsString('queue:restart', $artisan);
        $this->assertStringNotContainsString('migrate', $artisan);
    }

    public function test_unused_hashed_assets_are_removed_only_after_the_retention_period(): void
    {
        $release = $this->writeRelease('new');
        touch($this->home.'/web/build/assets/app-old.js', time() - 40 * 86400);
        $this->write('web/build/assets/app-recent.js', 'recent');
        // Shipped again by this release, although the copy on the server is old.
        $this->write('web/build/assets/app-new.js', 'new');
        touch($this->home.'/web/build/assets/app-new.js', time() - 40 * 86400);

        $this->assertSame(0, $this->apply($release)->getExitCode());

        $this->assertFileDoesNotExist($this->home.'/web/build/assets/app-old.js');
        $this->assertFileExists($this->home.'/web/build/assets/app-recent.js');
        $this->assertFileExists($this->home.'/web/build/assets/app-new.js');
    }

    public function test_previous_version_can_be_put_back(): void
    {
        $this->assertSame(0, $this->apply($this->writeRelease('new'))->getExitCode());
        $previous = glob($this->home.'/portal/previous-*')[0];

        // Two runs in one second would share a backup directory name.
        sleep(1);
        $process = $this->apply($previous);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('old', $this->read('portal/app/version.txt'));
        $this->assertSame('old', $this->read('portal/vendor/version.txt'));
        $this->assertFileExists($this->home.'/portal/resources/removed.blade.php');
        $this->assertSame('{"v":"old"}', $this->read('web/build/manifest.json'));
    }

    public function test_incomplete_release_changes_nothing(): void
    {
        $release = $this->writeRelease('new');
        $this->files->deleteDirectory($release.'/vendor');

        $process = $this->apply($release);

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('vendor/ is missing', $process->getErrorOutput());
        $this->assertSame('old', $this->read('portal/app/version.txt'));
        $this->assertSame([], glob($this->home.'/portal/previous-*'));
    }

    public function test_packages_for_a_newer_php_are_refused_before_any_change(): void
    {
        $release = $this->writeRelease('new');
        file_put_contents($release.'/vendor/composer/platform_check.php', '<?php exit(1);');

        $process = $this->apply($release);

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertSame('old', $this->read('portal/app/version.txt'));
    }

    public function test_migrations_run_only_on_request_and_in_maintenance_mode(): void
    {
        $this->assertSame(0, $this->apply($this->writeRelease('new'), ['MIGRATE' => '1'])->getExitCode());

        $this->assertMatchesRegularExpression('/down --retry=30.*migrate --force.*up.*config:cache/s', $this->read('artisan.log'));
    }

    private function writeInstalledVersion(): void
    {
        $this->writeVersion('portal', 'old');
        $this->write('portal/.env', 'SECRET=1');
        $this->write('portal/bootstrap/cache/packages.php', '<?php return [];');
        $this->write('portal/resources/removed.blade.php', 'old view');
        $this->write('web/build/assets/app-old.js', 'old');
        $this->write('web/build/manifest.json', '{"v":"old"}');
        $this->write('web/assets/js/site.js', 'old');
        $this->write('web/.htaccess', 'cpanel php handler');
    }

    private function writeRelease(string $version): string
    {
        $this->writeVersion('release', $version);
        $this->write('release/public/build/assets/app-new.js', $version);
        $this->write('release/public/build/manifest.json', '{"v":"'.$version.'"}');
        $this->write('release/public/assets/js/site.js', $version);
        $this->write('release/public/.htaccess', 'release rules');

        return $this->home.'/release';
    }

    private function writeVersion(string $directory, string $version): void
    {
        foreach (['app', 'config', 'database', 'lang', 'resources', 'routes', 'vendor'] as $path) {
            $this->write("{$directory}/{$path}/version.txt", $version);
        }
        foreach (['composer.json', 'composer.lock', 'bootstrap/app.php', 'bootstrap/providers.php', 'vendor/autoload.php'] as $path) {
            $this->write("{$directory}/{$path}", $version);
        }
        $this->write("{$directory}/vendor/composer/platform_check.php", '<?php');
        $this->write("{$directory}/artisan", '<?php file_put_contents(getenv("ARTISAN_LOG"), implode(" ", array_slice($argv, 1))."\n", FILE_APPEND);');
        $this->write("{$directory}/RELEASE", $version."\n");
    }

    private function apply(string $release, array $environment = []): Process
    {
        $process = new Process([$this->shell, dirname(__DIR__, 3).'/scripts/apply-release.sh', $release], $this->home, [
            'APPPATH' => $this->home.'/portal',
            'WEBPATH' => $this->home.'/web',
            'PHP' => str_replace('\\', '/', PHP_BINARY),
            'ARTISAN_LOG' => $this->home.'/artisan.log',
            ...$environment,
        ]);
        $process->setTimeout(60)->run();

        return $process;
    }

    private function write(string $path, string $contents): void
    {
        $this->files->ensureDirectoryExists(dirname($this->home.'/'.$path));
        file_put_contents($this->home.'/'.$path, $contents);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($this->home.'/'.$path);
    }
}
