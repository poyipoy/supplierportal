<?php

namespace Tests\Feature\Architecture;

use Illuminate\Support\Facades\Route;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * The drill arrow opens the row action whose key equals the grid's `drill-action`. When the key
 * matches no row action the arrow cell is silently empty and, because the grid hides its Actions
 * column, the rows offer no way to open a record (the QC waiting queue, 15 December 2026).
 */
class GridDrillActionContractTest extends TestCase
{
    /** Grid helpers that never build row actions of their own. */
    private const PLUMBING = ['GridResponse', 'GridCells', 'GridAction', 'GridQueryApplier', 'GridRequest', 'TableViewRegistry'];

    public function test_every_remote_grid_drill_action_is_emitted_by_its_endpoint(): void
    {
        $checked = 0;
        $missing = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            if (! str_ends_with((string) $file, '.blade.php')) {
                continue;
            }
            preg_match_all('/<x-ui\.ag-grid\b.*?(?:\/>|>\s*\n)/s', (string) file_get_contents((string) $file), $grids);
            foreach ($grids[0] as $grid) {
                if (preg_match('/(?<!:)drill-action="([\w.-]+)"/', $grid, $drill) !== 1
                    || preg_match('/:data-url="\s*route\(\s*\'([\w.-]+)\'/', $grid, $url) !== 1) {
                    continue;
                }
                [$controller, $method] = explode('@', (string) Route::getRoutes()->getByName($url[1])?->getActionName());
                $seen = [];
                $checked++;
                if (preg_match("/(?:key:|'key' =>)\s*'".preg_quote($drill[1], '/')."'/", $this->sourceReachableFrom($controller, $method, $seen)) !== 1) {
                    $missing[] = basename(dirname((string) $file)).'/'.basename((string) $file).' asks for ['.$drill[1].'] but '.$url[1].' never emits it';
                }
            }
        }

        $this->assertSame([], $missing);
        $this->assertGreaterThan(40, $checked, 'The sweep still finds the remote grids.');
    }

    /** Source of the endpoint plus the methods it calls on itself and on grid builders. */
    private function sourceReachableFrom(string $class, string $method, array &$seen): string
    {
        if (isset($seen[$class.'::'.$method]) || ! method_exists($class, $method)) {
            return '';
        }
        $seen[$class.'::'.$method] = true;

        $reflection = new ReflectionMethod($class, $method);
        $lines = (array) file((string) $reflection->getFileName());
        $own = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
        $source = $own;

        preg_match_all('/(?:\$this->|self::|static::)(\w+)\(/', $own, $internal);
        foreach (array_unique($internal[1]) as $name) {
            $source .= $this->sourceReachableFrom($reflection->getDeclaringClass()->getName(), $name, $seen);
        }

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof ReflectionNamedType || ! str_starts_with($type->getName(), 'App\\')) {
                continue;
            }
            preg_match_all('/\$'.$parameter->getName().'->(\w+)\(/', $own, $calls);
            foreach (array_unique($calls[1]) as $name) {
                $source .= $this->sourceReachableFrom($type->getName(), $name, $seen);
            }
        }

        preg_match_all('/^use (App\\\\Support\\\\Grid\\\\(\w+));/m', implode('', $lines), $imports, PREG_SET_ORDER);
        foreach ($imports as [, $import, $short]) {
            if (in_array($short, self::PLUMBING, true)) {
                continue;
            }
            preg_match_all('/\b'.$short.'::(\w+)\(/', $own, $calls);
            foreach (array_unique($calls[1]) as $name) {
                $source .= $this->sourceReachableFrom($import, $name, $seen);
            }
        }

        return $source;
    }
}
