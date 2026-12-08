<?php

namespace Tests\Feature;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class DataTablesPreferenceTest extends TestCase
{
    public function test_ag_grids_inherit_shared_page_size_preference_without_legacy_datatables_globals(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertNotFalse($layout);
        $this->assertStringNotContainsString('dataTables.min.js', $layout);
        $this->assertStringNotContainsString('window.AdasiDataTable', $layout);
        $this->assertStringContainsString('window.AdasiPreferences = Object.freeze({', $layout);
        $this->assertStringContainsString('pageSize: Number(preferences.pageSize)', $layout);

        $agGridRuntime = file_get_contents(resource_path('js/grid/adasi-ag-grid.js'));
        $this->assertNotFalse($agGridRuntime);
        $this->assertStringContainsString('win?.AdasiPreferences?.pageSize', $agGridRuntime);
        $this->assertStringContainsString('[10, 25, 50, 100]', $agGridRuntime);

        $agGridComponent = file_get_contents(resource_path('views/components/ui/ag-grid.blade.php'));
        $this->assertNotFalse($agGridComponent);
        $this->assertStringContainsString("'pageSizes' => [10, 25, 50, 100]", $agGridComponent);
    }

    public function test_zero_blade_views_hardcode_legacy_datatables_page_length(): void
    {
        $viewRoot = resource_path('views');
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewRoot));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($viewRoot) + 1));
            $contents = file_get_contents($file->getPathname());
            $this->assertNotFalse($contents);
            $this->assertStringNotContainsString('pageLength:', $contents, $relative);
            $this->assertStringNotContainsString('window.AdasiDataTable', $contents, $relative);
        }
    }
}
