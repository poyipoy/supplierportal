<?php

namespace Tests\Feature\Grid;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Grid-First Workspace Contract, PR-0: the opt-in command bar of <x-ui.ag-grid> and the
 * export bridge components. Legacy grids (no `command-bar`) must render exactly as before.
 */
class GridCommandBarComponentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
    }

    private function renderGrid(string $attributes = '', string $slots = ''): string
    {
        return Blade::render(
            '<x-ui.ag-grid id="poGrid" title="Purchase Orders" description="All purchase orders" data-url="/grid" :columns="[]" table-key="purchasing.po" '.$attributes.'>'.$slots.'</x-ui.ag-grid>'
        );
    }

    public function test_legacy_grid_keeps_existing_toolbar_without_command_bar(): void
    {
        $html = $this->renderGrid();

        $this->assertStringContainsString('ui-ag-grid__toolbar-controls', $html);
        $this->assertStringContainsString('All purchase orders', $html);
        $this->assertStringNotContainsString('data-grid-command-bar', $html);
        $this->assertStringNotContainsString('data-adasi-grid-commands', $html);
        $this->assertStringNotContainsString('data-adasi-grid-find', $html);
        $this->assertStringContainsString('<dd>Focus global search input</dd>', $html);
    }

    public function test_command_bar_replaces_title_block_and_exposes_infor_style_commands(): void
    {
        $html = $this->renderGrid('command-bar searchable');

        $this->assertStringContainsString('data-grid-command-bar', $html);
        $this->assertStringNotContainsString('ui-ag-grid__toolbar-controls', $html);
        $this->assertMatchesRegularExpression('/<h2 id="poGrid-title" class="tw:sr-only">Purchase Orders<\/h2>/', $html);
        $this->assertStringNotContainsString('All purchase orders', $html, 'The description moves to the help dialog, not the bar.');
        $this->assertMatchesRegularExpression('/role="group"\s+aria-label="Purchase Orders table commands"\s+data-adasi-grid-commands/', $html);

        // Find is collapsed behind an icon until used or pre-filled.
        $this->assertMatchesRegularExpression('/aria-controls="poGrid-find"\s+aria-expanded="false"/', $html);
        // The <search> landmark carries its own accessible name (D12).
        $this->assertMatchesRegularExpression('/<search\s+id="poGrid-find"\s+class="ui-ag-find"\s+aria-label="Search this table"\s+data-adasi-grid-find\s+hidden/', $html);
        $this->assertMatchesRegularExpression('/type="search"\s+name="search"/', $html);
        $this->assertStringContainsString('maxlength="200"', $html);
        $this->assertStringContainsString('<label for="poGrid-find-input" class="tw:sr-only">Search this table</label>', $html);

        // Clear filters keeps its slot: aria-disabled, never removed or `disabled`.
        $this->assertMatchesRegularExpression('/aria-disabled="true"\s+data-ui-tooltip="Clear Filters"\s+data-adasi-grid-clear-all/', $html);

        // Views stays a text menu; Columns lives in the Settings menu.
        $this->assertStringContainsString('data-adasi-grid-views-trigger', $html);
        $this->assertMatchesRegularExpression('/aria-label="Table settings"\s+data-ui-tooltip="Table settings"/', $html);
        $this->assertMatchesRegularExpression('/role="menuitem"[^>]*data-adasi-grid-columns-trigger/', $html);

        // Infor LN "Filter": a toggle button (aria-pressed) named by sr-only text, next to Find.
        $this->assertMatchesRegularExpression('/aria-pressed="true"\s+data-ui-tooltip="Filter row \(-\)"\s+data-adasi-grid-qbe-toggle/', $html);
        $this->assertStringContainsString('<span class="tw:sr-only">Filter row</span>', $html);
        $this->assertStringNotContainsString('menuitemcheckbox', $html);

        // Infor LN First/Previous/Next/Last set, hidden until rows load; Bookmark/Favorite wait for the shell.
        $this->assertMatchesRegularExpression('/role="group" aria-label="Record navigation" data-command-group="navigate" hidden/', $html);
        foreach (['first' => 'First records', 'previous' => 'Previous records', 'next' => 'Next records', 'last' => 'Last records'] as $kind => $label) {
            $this->assertMatchesRegularExpression('/aria-label="'.$label.'"\s+aria-disabled="true"\s+data-ui-tooltip="[^"]+"\s+data-adasi-grid-nav="'.$kind.'"/', $html);
        }
        $this->assertMatchesRegularExpression('/data-command-group="personal" hidden/', $html);
        $this->assertMatchesRegularExpression('/aria-pressed="false"[^>]*data-adasi-grid-bookmark\s+hidden/', $html);
        $this->assertMatchesRegularExpression('/aria-pressed="false"[^>]*data-adasi-grid-favorite\s+hidden/', $html);

        // Help: Infor LN groups, `f` opens Find, `/` goes to the filter row, single-key switch (WCAG 2.1.4).
        $this->assertMatchesRegularExpression('/aria-label="Help"\s+aria-haspopup="dialog"/', $html);
        $this->assertStringContainsString('Open Find (search this table)', $html);
        $this->assertStringContainsString('Go to the first cell in the filter row', $html);
        $this->assertStringContainsString('Session actions', $html);
        $this->assertStringContainsString('Record navigation', $html);
        $this->assertStringNotContainsString('<dd>Focus global search input</dd>', $html);
        $this->assertMatchesRegularExpression('/role="switch"[^>]*aria-describedby="poGrid-single-key-hint"[^>]*data-adasi-grid-shortcuts-enabled/s', $html);
        $this->assertStringContainsString('<label for="poGrid-single-key"', $html);
    }

    public function test_grid_mode_defaults_to_auto_and_accepts_records(): void
    {
        $this->assertStringContainsString('data-grid-mode="auto"', $this->renderGrid('command-bar'));
        $this->assertStringContainsString('data-grid-mode="records"', $this->renderGrid('command-bar mode="records"'));
        $this->assertStringContainsString('data-grid-mode="auto"', $this->renderGrid('command-bar mode="bogus"'));

        // Infinite grids have no record sets, so no set navigation.
        $infinite = $this->renderGrid('command-bar mode="infinite"');
        $this->assertStringNotContainsString('data-adasi-grid-nav=', $infinite);
        $this->assertStringNotContainsString('<dd>Next / previous set of records</dd>', $infinite, 'The i18n JSON still carries the string; the help list must not.');
    }

    /**
     * Browser regression (9 Dec 2026): the layout's page-level `?` help ran first, called preventDefault()
     * and opened its own dialog, so the grid (which ignores handled events) never opened its Infor help.
     * The layout help is now a fallback that runs after dispatch only when nothing claimed the key, and the
     * grid help repeats the page-level Alt + D shortcut so nothing is lost when it takes over.
     */
    public function test_grid_help_owns_question_mark_and_layout_help_is_a_fallback(): void
    {
        $layout = (string) file_get_contents(resource_path('views/layouts/app.blade.php'));
        $handler = substr($layout, (int) strpos($layout, '{{-- Keyboard Shortcuts --}}'));

        $this->assertMatchesRegularExpression('/addEventListener\(\'keydown\', function \(e\) \{\s+if \(e\.defaultPrevented\) \{\s+return;/', $handler);
        $this->assertMatchesRegularExpression('/if \(e\.key === \'\?\'\) \{\s+setTimeout\(function \(\) \{\s+if \(e\.defaultPrevented/', $handler);
        $this->assertDoesNotMatchRegularExpression('/if \(e\.key === \'\?\'\) \{\s+e\.preventDefault\(\);/', $handler);

        $this->assertStringContainsString('<dd>Back to Dashboard</dd>', $this->renderGrid('command-bar'));
    }

    /**
     * Browser regression (9 Dec 2026): the help dialog was a tall single column that outgrew the viewport
     * and was clipped. It is now a wide dialog whose shortcut groups sit side by side, so it fits without
     * scrolling; no scroll region or extra tab stop is rendered.
     */
    public function test_help_dialog_lays_shortcut_groups_side_by_side(): void
    {
        $html = $this->renderGrid('command-bar');

        $this->assertMatchesRegularExpression('/data-adasi-grid-shortcuts-dialog\s*>\s*<div class="modal-dialog">/', $html);
        $this->assertStringNotContainsString('modal-dialog-scrollable', $html);
        $this->assertDoesNotMatchRegularExpression('/<div class="modal-body[^"]*" tabindex="0"/', $html);
        $this->assertSame(1, substr_count($html, 'class="ui-ag-shortcuts-columns"'));
        $this->assertSame(3, substr_count($html, 'class="ui-ag-shortcuts-column"'), 'General, Actions and Navigation each get a column.');
    }

    public function test_initial_search_opens_find_and_is_escaped(): void
    {
        $html = $this->renderGrid('command-bar searchable search-name="q" initial-search="<b>001</b>"');

        $this->assertMatchesRegularExpression('/aria-controls="poGrid-find"\s+aria-expanded="true"/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-adasi-grid-find\s+hidden/', $html);
        $this->assertStringContainsString('name="q"', $html);
        $this->assertStringContainsString('value="&lt;b&gt;001&lt;/b&gt;"', $html);
        $this->assertStringNotContainsString('<b>001</b>', $html);
    }

    public function test_search_name_outside_allowlist_falls_back_to_search(): void
    {
        $html = $this->renderGrid('command-bar searchable search-name="supplier_id"');

        $this->assertMatchesRegularExpression('/type="search"\s+name="search"/', $html);
    }

    public function test_slots_render_create_references_commands_and_export_menus(): void
    {
        $html = $this->renderGrid('command-bar', <<<'BLADE'
<x-slot:create><x-ui.grid-command create href="/purchasing/requisitions/create" /></x-slot:create>
<x-slot:export><x-export.grid-menu export-key="purchasing.po" /></x-slot:export>
<x-slot:references><x-ui.grid-command-item href="/purchasing/dashboard">Dashboard</x-ui.grid-command-item></x-slot:references>
<x-slot:commands><x-ui.grid-command-item modal="#consolidateModal">Consolidate…</x-ui.grid-command-item></x-slot:commands>
<x-slot:help>Purchase orders generated from awards.</x-slot:help>
BLADE);

        $this->assertMatchesRegularExpression('/<a href="\/purchasing\/requisitions\/create" class="ui-ag-command ui-motion ui-focus-ring ui-ag-command--create"\s+data-adasi-grid-create\s*>/', $html);
        $this->assertStringContainsString('<span class="ui-ag-command__label">New</span>', $html);
        $this->assertStringNotContainsString('variant="primary"', $html);
        $this->assertStringNotContainsString('tw:bg-primary ', $html);

        $this->assertStringContainsString('<span class="ui-ag-command__label">References</span>', $html);
        $this->assertStringContainsString('<span class="ui-ag-command__label">Actions</span>', $html);
        $this->assertMatchesRegularExpression('/<a href="\/purchasing\/dashboard" role="menuitem" class="dropdown-item ui-ag-command-item">/', $html);
        $this->assertMatchesRegularExpression('/role="menuitem"\s+data-ui-modal-open="#consolidateModal"/', $html);

        $this->assertMatchesRegularExpression('/aria-label="Export" data-ui-tooltip="Export"/', $html);
        $this->assertMatchesRegularExpression('/data-export-quick(="data-export-quick")? data-export-for="purchasing.po"/', $html);
        $this->assertMatchesRegularExpression('/data-ui-modal-open="#advanced-export-purchasing-po"[^>]*data-export-open(="data-export-open")? data-export-for="purchasing.po"/', $html);
        $this->assertStringContainsString('Advanced export…', $html);

        $this->assertStringContainsString('About this page', $html);
        $this->assertStringContainsString('Purchase orders generated from awards.', $html);

        // Every menu is a Popover API disclosure wired for AdasiDropdown.
        $this->assertSame(
            substr_count($html, 'data-ui-dropdown-trigger'),
            substr_count($html, 'data-ui-dropdown-menu'),
        );
        $this->assertSame(4, substr_count($html, 'role="menu"'), 'References, Actions, Export, Settings');
    }

    public function test_scope_chips_render_hidden_inputs_and_reject_unsafe_names(): void
    {
        $html = Blade::render(
            '<x-ui.ag-grid id="poGrid" title="Purchase Orders" data-url="/grid" :columns="[]" command-bar :scope-chips="$chips" />',
            ['chips' => [
                ['name' => 'supplier_id', 'value' => 'aB3x', 'label' => 'Supplier', 'valueLabel' => '<i>Sumitomo</i>'],
                ['name' => 'bad name', 'value' => 'x', 'label' => 'Bad'],
                ['name' => 'status', 'value' => '   ', 'label' => 'Empty'],
            ]]
        );

        $this->assertStringContainsString('<input type="hidden" name="supplier_id" value="aB3x" data-adasi-grid-scope-input>', $html);
        $this->assertStringContainsString('data-adasi-grid-scope-chip="supplier_id"', $html);
        $this->assertStringContainsString('&lt;i&gt;Sumitomo&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('<i>Sumitomo</i>', $html);
        $this->assertStringContainsString('aria-label="Remove filter Supplier: &lt;i&gt;Sumitomo&lt;/i&gt;"', $html);
        $this->assertStringNotContainsString('bad name', $html);
        $this->assertStringNotContainsString('name="status"', $html);
        // Not searchable: the find host exists only to carry scope inputs and stays hidden, with no toggle.
        $this->assertStringNotContainsString('data-adasi-grid-find-toggle', $html);
        $this->assertMatchesRegularExpression('/data-adasi-grid-find\s+hidden/', $html);
    }

    public function test_advanced_modal_external_triggers_bind_to_grid_state(): void
    {
        $html = Blade::render(
            '<x-export.advanced-modal export-key="purchasing.po" action="/export" triggers="external" grid-source="#poGrid" :grid-map="$map" />',
            ['map' => ['status' => 'status', 'created_at' => ['from' => 'start_date', 'to' => 'end_date']]]
        );

        $this->assertStringContainsString('data-export-triggers="external"', $html);
        $this->assertStringContainsString('data-export-grid-source="#poGrid"', $html);
        $this->assertStringContainsString('data-export-grid-map=\'{"status":"status","created_at":{"from":"start_date","to":"end_date"}}\'', $html);
        $this->assertStringNotContainsString('data-export-quick', $html);
        $this->assertStringNotContainsString('data-export-open', $html);
        $this->assertStringContainsString('data-export-grid-warning hidden role="status"', $html);
        $this->assertStringContainsString('grid_unmapped_filters', $html);
    }

    public function test_advanced_modal_rejects_unsafe_grid_source_and_keeps_inline_default(): void
    {
        $html = Blade::render('<x-export.advanced-modal export-key="purchasing.po" action="/export" grid-source="#x&quot;onclick" />');

        $this->assertStringContainsString('data-export-triggers="inline"', $html);
        $this->assertStringNotContainsString('data-export-grid-source', $html);
        $this->assertStringContainsString('data-export-quick', $html);
        $this->assertStringContainsString('data-export-open', $html);
    }
}
