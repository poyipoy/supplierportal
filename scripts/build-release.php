<?php

declare(strict_types=1);

/*
 * Builds one ZIP for a manual upload to the server, which cannot run Composer or npm.
 * Usage: php scripts/build-release.php [git-ref] [output-directory]
 * Only committed files are packaged. Guide: docs/guides/MANUAL-RELEASE.md
 */

const APP_PATHS = [
    'app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes',
    'artisan', 'composer.json', 'composer.lock',
];

const BUILD_ONLY_PATHS = ['package.json', 'package-lock.json', 'vite.config.js', 'tailwind.config.js'];

const NEVER_SHIPPED = [
    'database/sql/archive',
    'database/seeders/DatabaseSeeder.php',
    'database/seeders/EmployeePortalAccountSeeder.php',
    'database/seeders/StressTestSeeder.php',
    'database/seeders/HistoricalProcurementSeeder.php',
    'database/seeders/ThreeWayMatchDemoSeeder.php',
    'database/seeders/LocalInvoiceSampleSeeder.php',
    'database/seeders/SampleDataSeeder.php',
    // The server keeps its own front controller, which points at the application directory.
    'public/index.php',
];

const LOWEST_SERVER_PHP = '8.2';

$root = dirname(__DIR__);
chdir($root);

$ref = $argv[1] ?? 'HEAD';
$commit = trim((string) shell_exec('git rev-parse --verify --short=10 '.escapeshellarg($ref.'^{commit}')));
if ($commit === '') {
    fail("Unknown git reference: {$ref}");
}

$output = rtrim($argv[2] ?? $root.'/scratch/releases', '/\\');
$stage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'adasi-release-'.$commit.'-'.getmypid();
$release = "release-{$commit}";
$target = "{$stage}/{$release}";

if (! is_dir($output) && ! mkdir($output, 0777, true)) {
    fail("Cannot create {$output}");
}
mkdir($target, 0777, true);
register_shutdown_function(static fn () => remove($stage));

step("Export {$commit}");
$sourceZip = "{$stage}/source.zip";
run('git -c core.autocrlf=false archive --format=zip -o '.escapeshellarg($sourceZip).' '.escapeshellarg($commit).' -- '
    .implode(' ', array_map('escapeshellarg', [...APP_PATHS, ...BUILD_ONLY_PATHS])), $root);
$zip = new ZipArchive;
if ($zip->open($sourceZip) !== true || ! $zip->extractTo($target)) {
    fail('Cannot extract the exported source.');
}
$zip->close();

foreach (NEVER_SHIPPED as $path) {
    remove("{$target}/{$path}");
}
foreach (glob("{$target}/database/seeders/*Dummy*") ?: [] as $path) {
    remove($path);
}
remove("{$target}/bootstrap/cache");

step('Install production Composer packages');
run('composer install --no-dev --prefer-dist --optimize-autoloader --no-scripts --no-interaction --no-progress', $target);
assertVendorRunsOnLowestPhp("{$target}/vendor/composer/platform_check.php");

step('Build frontend assets');
$npm = PHP_OS_FAMILY === 'Windows' ? 'npm.cmd' : 'npm';
run("{$npm} ci --no-audit --no-fund", $target);
run("{$npm} run build", $target);
assertManifestComplete("{$target}/public/build");

remove("{$target}/node_modules");
foreach (BUILD_ONLY_PATHS as $path) {
    remove("{$target}/{$path}");
}
copy("{$root}/scripts/apply-release.sh", "{$target}/apply-release.sh");
file_put_contents("{$target}/RELEASE", $commit."\n");

step('Write the ZIP');
$archive = "{$output}/{$release}.zip";
if (is_file($archive)) {
    unlink($archive);
}
$count = writeZip($stage, $release, $archive);

printf("\n%s\n%d files, %.1f MB\nSHA-256 %s\n", $archive, $count, filesize($archive) / 1048576, hash_file('sha256', $archive));

function step(string $message): void
{
    fwrite(STDOUT, "\n== {$message}\n");
}

function fail(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(1);
}

function run(string $command, string $directory): void
{
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $directory);
    $exit = is_resource($process) ? proc_close($process) : 1;
    if ($exit !== 0) {
        fail("Command failed ({$exit}): {$command}");
    }
}

function remove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @chmod($path, 0666);
        unlink($path);

        return;
    }
    if (! is_dir($path)) {
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        remove($entry->getPathname());
    }
    rmdir($path);
}

function assertVendorRunsOnLowestPhp(string $platformCheck): void
{
    $required = is_file($platformCheck) && preg_match('/PHP_VERSION_ID >= (\d+)/', (string) file_get_contents($platformCheck), $match) === 1
        ? (int) $match[1]
        : 0;
    [$major, $minor] = array_map('intval', explode('.', LOWEST_SERVER_PHP));
    if ($required >= $major * 10000 + ($minor + 1) * 100) {
        fail('The production packages need PHP id '.$required.', newer than PHP '.LOWEST_SERVER_PHP.'.');
    }
}

function assertManifestComplete(string $build): void
{
    $manifest = json_decode((string) file_get_contents("{$build}/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    foreach ($manifest as $entry) {
        foreach ([$entry['file'], ...($entry['css'] ?? []), ...($entry['assets'] ?? [])] as $file) {
            if (! is_file("{$build}/{$file}")) {
                fail("The build manifest names a missing file: {$file}");
            }
        }
    }
}

function writeZip(string $base, string $folder, string $archive): int
{
    $zip = new ZipArchive;
    if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fail("Cannot write {$archive}");
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$base}/{$folder}", FilesystemIterator::SKIP_DOTS));
    $count = 0;
    foreach ($files as $file) {
        $name = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
        $zip->addFile($file->getPathname(), $name);
        // ZIPs written on Windows carry no Unix mode, and unzip would then leave files unreadable for the web server.
        $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, (0100644 << 16));
        $count++;
    }
    if (! $zip->close()) {
        fail("Cannot finish {$archive}");
    }

    return $count;
}
