<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

class SurfaceHierarchyTest extends TestCase
{
    public function test_internal_workspace_uses_layered_surface_tokens_without_changing_auth_background(): void
    {
        $styles = file_get_contents(resource_path('css/tokens.css'))."\n".file_get_contents(resource_path('css/app.css'));
        $authStyles = file_get_contents(resource_path('css/tokens.css'))."\n".file_get_contents(resource_path('css/auth.css'));

        $this->assertStringContainsString('--md-background: #E5E9F0;', $styles);
        $this->assertStringContainsString('--ui-workspace-bg: #E5E9F0;', $styles);
        $this->assertStringContainsString('--md-background: #14171B;', $styles);
        $this->assertStringContainsString('--ui-workspace-bg: #14171B;', $styles);
        $this->assertStringContainsString('--ui-shadow-surface:', $styles);
        $this->assertStringContainsString('--ui-surface-primary: var(--md-surface);', $styles);
        $this->assertStringContainsString('--ui-surface-secondary: var(--md-surface-container);', $styles);
        $this->assertStringContainsString('--ui-surface-subtle: var(--md-surface-container-low);', $styles);
        $this->assertStringContainsString('--ui-surface-border: var(--md-outline);', $styles);
        $this->assertStringContainsString('--ui-surface-divider: var(--md-outline-variant);', $styles);
        $this->assertStringContainsString('--ui-control-border: var(--md-outline-strong);', $styles);
        $this->assertStringContainsString('background-color: var(--ui-workspace-bg);', $styles);
        $this->assertStringContainsString('background: var(--md-background);', $authStyles);
        $this->assertMatchesRegularExpression('/\.adasi-toast\s*\{[^}]*background:\s*var\(--ui-dialog-bg\);/s', $styles);
        $this->assertMatchesRegularExpression('/\.adasi-toast\s*\{[^}]*background:\s*var\(--ui-dialog-bg\);/s', $authStyles);
        $this->assertMatchesRegularExpression('/\.notification-dropdown\s*\{[^}]*border:\s*1px solid var\(--md-outline\);[^}]*background:\s*var\(--ui-menu-bg\);/s', $styles);
    }

    public function test_shared_static_components_use_strong_outer_boundaries_and_surface_micro_elevation(): void
    {
        $componentPaths = [
            'views/components/ui/card.blade.php',
            'views/components/ui/data-table.blade.php',
            'views/components/ui/form-section.blade.php',
            'views/components/ui/metric-card.blade.php',
            'views/components/ui/toolbar.blade.php',
            'views/components/ui/mmt-workspace.blade.php',
            'views/components/purchasing/comparison-tabs.blade.php',
            'views/components/ui/section.blade.php',
            'views/components/ui/dialog.blade.php',
            'views/components/ui/drawer.blade.php',
            'views/components/ui/smart-panel.blade.php',
        ];

        foreach ($componentPaths as $componentPath) {
            $source = file_get_contents(resource_path($componentPath));

            $this->assertStringContainsString('tw:border-outline', $source, "Missing strong outer border in {$componentPath}");
            $this->assertStringNotContainsString('tw:shadow-ui-1', $source, "Static elevation remains in {$componentPath}");
        }

        // Card surface (UI_FLUSH_LAYOUT_ENABLED=false) keeps today's boundaries and micro-elevation.
        config(['ui.flush_layout.enabled' => false]);
        $dataTable = Blade::render('<x-ui.data-table title="Records"><table><tbody><tr><td>One</td></tr></tbody></table></x-ui.data-table>');
        $formSection = Blade::render('<x-ui.form-section title="Details"><x-ui.input name="name" label="Name" /></x-ui.form-section>');
        $metric = Blade::render('<x-ui.metric-card label="Open records" value="12" icon="clipboard-list" />');

        $this->assertStringContainsString('tw:bg-surface', $dataTable);
        $this->assertStringContainsString('tw:shadow-ui-surface', $dataTable);
        $this->assertStringNotContainsString('tw:bg-surface-container', $dataTable);
        $this->assertStringContainsString('tw:bg-surface', $formSection);
        $this->assertStringContainsString('tw:shadow-ui-surface', $formSection);
        $this->assertStringNotContainsString('tw:bg-surface-container', $formSection);
        $this->assertStringContainsString('tw:border-outline-strong', $formSection);
        $this->assertStringContainsString('tw:bg-surface', $metric);
        $this->assertStringContainsString('tw:shadow-ui-surface', $metric);
        $this->assertStringNotContainsString('tw:bg-surface-container', $metric);

        // Flush surface (Infor LN session): flat group boxes, no radius or card shadow.
        config(['ui.flush_layout.enabled' => true]);
        $flushTable = Blade::render('<x-ui.data-table title="Records"><table><tbody><tr><td>One</td></tr></tbody></table></x-ui.data-table>');
        $flushSection = Blade::render('<x-ui.form-section title="Details"><x-ui.input name="name" label="Name" /></x-ui.form-section>');
        $flushMetric = Blade::render('<x-ui.metric-card label="Open records" value="12" icon="clipboard-list" :active="true" />');

        foreach (['data-table' => $flushTable, 'form-section' => $flushSection] as $name => $html) {
            $this->assertStringContainsString('ui-surface--flush', $html, "{$name} must render the flush group box");
            $this->assertStringContainsString('ui-flush-edge', $html, "{$name} must own its inline padding");
            $this->assertStringNotContainsString('tw:shadow-ui-surface', $html, "{$name} must drop the card shadow");
            $this->assertDoesNotMatchRegularExpression('/<section[^>]*tw:rounded-ui-md/', $html, "{$name} root must drop the card radius");
        }
        $this->assertStringContainsString('ui-surface__band', $flushSection);
        $this->assertStringContainsString('tw:border-outline-strong', $flushSection);
        $this->assertStringContainsString('ui-metric-card--flush', $flushMetric);
        $this->assertStringContainsString('aria-current="true"', $flushMetric);
        $this->assertStringNotContainsString('tw:ring-2', $flushMetric);
    }

    public function test_active_internal_views_do_not_bypass_surface_tokens_or_restore_static_card_shadows(): void
    {
        $directories = [
            'views/admin',
            'views/purchasing',
            'views/supplier',
            'views/qc',
            'views/profile',
            'views/conversations',
            'views/notifications',
            'views/exports',
            'views/finance',
            'views/local-invoices',
            'views/supplier-registrations',
        ];

        foreach ($directories as $directory) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path($directory)));

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = file_get_contents($file->getPathname());
                $relativePath = str_replace(resource_path().DIRECTORY_SEPARATOR, '', $file->getPathname());

                $this->assertDoesNotMatchRegularExpression(
                    '/\b(?:tw-)?bg-white\b|(?:background|background-color)\s*:\s*(?:white|#fff(?:fff)?)(?:\s|;|!)/i',
                    $source,
                    "Raw white surface bypass remains in {$relativePath}",
                );
                $this->assertStringNotContainsString(
                    'tw:shadow-ui-1',
                    $source,
                    "Default static-container shadow remains in {$relativePath}",
                );
                $this->assertDoesNotMatchRegularExpression(
                    '/\btw:shadow-(?:xs|xl)\b|\btw:rounded-xl\b/',
                    $source,
                    "Off-system shadow or oversized radius remains in {$relativePath}",
                );
                $this->assertDoesNotMatchRegularExpression(
                    '/<section\b[^>]*\btw:bg-surface-container\b/',
                    $source,
                    "Tonal top-level section remains in {$relativePath}",
                );
            }
        }
    }

    public function test_alerts_cards_and_sections_do_not_use_colored_left_stripes(): void
    {
        foreach (['info', 'success', 'warning', 'error'] as $tone) {
            $html = Blade::render('<x-ui.alert :tone="$tone" title="Notice">Status details</x-ui.alert>', ['tone' => $tone]);

            $this->assertStringContainsString('tw:border ', $html);
            $this->assertStringContainsString('tw:rounded-ui-md', $html);
            $this->assertStringNotContainsString('tw:border-s-4', $html);
            $this->assertStringNotContainsString('tw:border-l-4', $html);
            $this->assertStringNotContainsString('tw:border-s-2', $html);
            $this->assertStringNotContainsString('tw:border-l-2', $html);
        }

        $appCss = file_get_contents(resource_path('css/app.css'));
        $this->assertStringNotContainsString('border-inline-start-width: 3px;', $appCss);
        $this->assertStringNotContainsString('border-inline-start: 3px solid', $appCss);
        $this->assertStringNotContainsString('box-shadow: inset 3px 0 0', $appCss);

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views')));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relativePath = str_replace(resource_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
            if ($relativePath === 'views'.DIRECTORY_SEPARATOR.'welcome.blade.php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());

            $this->assertDoesNotMatchRegularExpression(
                '/\btw:border-[ls]-[2-9]\b/',
                $source,
                "Colored left stripe utility remains in {$relativePath}",
            );
        }
    }
}
