<?php

/**
 * Run from the project root with php tests/Support/menu-route-performance-benchmark.php.
 * Compares the original route-rule scan and the production index against the
 * same effective permissions and every registered named route. No business rows
 * are modified, no user identifiers are exported, and index construction is timed.
 */

use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\MenuAccess\MenuRouteAccessIndex;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment(['local', 'testing'])) {
    fwrite(STDERR, "The benchmark is restricted to local and testing environments.\n");
    exit(1);
}

config(['cache.default' => 'array']);
$runs = 31;
$routes = array_values(array_unique(array_filter(
    array_map(static fn ($route) => $route->getName(), Route::getRoutes()->getRoutes()),
    'is_string',
)));
$menuAccess = app(MenuAccessService::class);
$effectiveState = new ReflectionMethod(MenuAccessService::class, 'resolveEffectiveState');

$legacyAllows = static function (array $rules, string $routeName): bool {
    $bestScore = -1;
    $matchedAllowed = false;
    foreach ($rules as $rule) {
        if ($rule['exclude_patterns'] !== [] && Str::is($rule['exclude_patterns'], $routeName)) {
            continue;
        }
        $ruleScore = -1;
        foreach ($rule['patterns'] as $pattern) {
            if (Str::is($pattern, $routeName)) {
                $score = str_contains($pattern, '*')
                    ? strlen(str_replace('*', '', $pattern))
                    : 10000 + strlen($pattern);
                $ruleScore = max($ruleScore, $score);
            }
        }
        if ($ruleScore < 0) {
            continue;
        }
        if ($ruleScore > $bestScore) {
            $bestScore = $ruleScore;
            $matchedAllowed = $rule['allowed'];
        } elseif ($ruleScore === $bestScore && $rule['allowed']) {
            $matchedAllowed = true;
        }
    }

    return $bestScore < 0 || $matchedAllowed;
};

$summarize = static function (array $samples): array {
    sort($samples);

    return [
        'median_ms' => round($samples[intdiv(count($samples) - 1, 2)], 4),
        'p95_ms' => round($samples[(int) ceil(count($samples) * 0.95) - 1], 4),
        'samples_ms' => array_map(static fn (float $sample): float => round($sample, 4), $samples),
    ];
};

$results = [];
foreach (array_keys(config('menu_access.profiles', [])) as $profile) {
    $query = User::query()->where('is_active', true)->where('account_status', User::ACCOUNT_STATUS_ACTIVE)->orderBy('id');
    match ($profile) {
        'supplier:import' => $query->importEligible(),
        'supplier:local' => $query->localEligible(),
        default => $query->where('role', $profile),
    };
    $user = $query->first();
    if ($user === null) {
        $results[] = ['profile' => $profile, 'status' => 'skipped'];

        continue;
    }

    $rules = $effectiveState->invoke($menuAccess, $user, $profile)['route_rules'];
    $scan = static fn (): array => array_map(static fn (string $name): bool => $legacyAllows($rules, $name), $routes);
    $indexed = static function () use ($rules, $routes): array {
        $index = new MenuRouteAccessIndex($rules);

        return array_map(static fn (string $name): bool => $index->allows($name), $routes);
    };

    $expected = $scan();
    if ($expected !== $indexed()) {
        throw new RuntimeException("Authorization decisions differ for {$profile}.");
    }

    $samples = ['scan' => [], 'indexed' => []];
    for ($run = 0; $run < $runs; $run++) {
        // Alternate order to reduce systematic warm-cache and scheduling bias.
        $operations = $run % 2 === 0
            ? ['scan' => $scan, 'indexed' => $indexed]
            : ['indexed' => $indexed, 'scan' => $scan];
        foreach ($operations as $name => $operation) {
            $start = hrtime(true);
            $decisions = $operation();
            $samples[$name][] = (hrtime(true) - $start) / 1_000_000;
            if ($decisions !== $expected) {
                throw new RuntimeException("Authorization decisions differ for {$profile}.");
            }
        }
    }

    $before = $summarize($samples['scan']);
    $after = $summarize($samples['indexed']);
    $results[] = [
        'profile' => $profile,
        'status' => 'ok',
        'named_routes' => count($routes),
        'effective_rules' => count($rules),
        'decisions_identical' => true,
        'before' => $before,
        'after' => $after,
        'median_speedup' => round($before['median_ms'] / max(0.0001, $after['median_ms']), 2),
    ];
}

echo json_encode([
    'scope' => 'Menu rule matching, including index construction; excludes the HTTP request and database lookup.',
    'php' => PHP_VERSION,
    'laravel' => $app->version(),
    'runs_per_profile' => $runs,
    'profiles' => $results,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
