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

        // Find opens the Infor LN Search dialog (`<Title> - Search`) via aria-haspopup="dialog".
        $this->assertMatchesRegularExpression('/aria-haspopup="dialog"\s+aria-controls="poGrid-search"\s+aria-pressed="false"/', $html);
        // Scope host remains hidden; inline <search> input is gone in favor of the shared modal dialog.
        $this->assertMatchesRegularExpression('/<div\s+id="poGrid-find"\s+data-adasi-grid-find\s+hidden/', $html);
        $this->assertStringContainsString('<dialog', $html);
        $this->assertStringContainsString('id="poGrid-search"', $html);
        $this->assertStringContainsString('data-adasi-search-dialog', $html);
        $this->assertMatchesRegularExpression('/type="search"\s+name="search"/', $html);
        $this->assertStringContainsString('maxlength="200"', $html);
        $this->assertStringContainsString('aria-label="Search this table"', $html);

        // Infor LN Flush command bar moves Filter Row to the top-right corner toggle (`cornerFilter: true`)
        // and Clear Filters into the Settings menu (keeping aria-disabled, never removed or native `disabled`).
        $this->assertStringContainsString('"cornerFilter":true', $html);
        $this->assertStringContainsString('"hideActionsColumn":true', $html);
        $this->assertMatchesRegularExpression('/role="menuitem"[^>]*aria-disabled="true"[^>]*data-adasi-grid-clear-all/', $html);
        $this->assertStringContainsString('data-adasi-grid-duplicate', $html);
        $this->assertStringContainsString('data-adasi-grid-delete', $html);
        $this->assertStringContainsString('data-adasi-grid-doc-chain', $html);
        $this->assertStringContainsString('data-adasi-grid-text-notes', $html);
        $this->assertStringContainsString('data-adasi-grid-status-selection', $html);

        $withBulk = $this->renderGrid('command-bar', '<x-slot:bulkActions><button type="button">Batch Action</button></x-slot:bulkActions>');
        $this->assertStringContainsString('data-adasi-grid-bulk-inline', $withBulk);

        // Views stays a text menu; Columns lives in the Settings menu.
        $this->assertStringContainsString('data-adasi-grid-views-trigger', $html);
        $this->assertMatchesRegularExpression('/aria-label="Table settings"\s+data-ui-tooltip="Table settings"/', $html);
        $this->assertMatchesRegularExpression('/role="menuitem"[^>]*data-adasi-grid-columns-trigger/', $html);
        $this->assertStringNotContainsString('menuitemcheckbox', $html);

        $this->assertStringContainsString('<template data-adasi-grid-icon="list-filter-off">', $html);

        // Card mode (UI_FLUSH_LAYOUT_ENABLED=false) preserves the legacy top-bar Filter Row and Clear Filters buttons.
        config(['ui.flush_layout.enabled' => false]);
        $cardHtml = $this->renderGrid('command-bar searchable');
        $this->assertMatchesRegularExpression('/aria-disabled="true"\s+data-ui-tooltip="Clear Filters"\s+data-adasi-grid-clear-all/', $cardHtml);
        $this->assertMatchesRegularExpression('/aria-pressed="true"\s+data-ui-tooltip="Filter row \(-\)"\s+data-adasi-grid-qbe-toggle/', $cardHtml);
        $this->assertStringContainsString('ui-filter-icon-on', $cardHtml);
        $this->assertStringContainsString('ui-filter-icon-off', $cardHtml);
        config(['ui.flush_layout.enabled' => true]);

        // Infor LN Main Index Toolbar exposes Save & Exit, Save, Revert, New, Duplicate, Delete, Refresh, Print, Find, Hierarchy,
        // First/Previous/Next/Last set, standalone Bookmark/Favorite, Text/Notes, Views, References, Actions, Help dropdown, and Settings dropdown.
        $this->assertStringContainsString('data-adasi-grid-save-exit', $html);
        $this->assertStringContainsString('data-adasi-grid-save', $html);
        $this->assertStringContainsString('data-adasi-grid-revert', $html);
        $this->assertMatchesRegularExpression('/role="group" aria-label="Record navigation" data-command-group="navigate"/', $html);
        foreach (['first' => 'First records', 'previous' => 'Previous records', 'next' => 'Next records', 'last' => 'Last records'] as $kind => $label) {
            $this->assertMatchesRegularExpression('/aria-label="'.$label.'"\s+aria-disabled="true"\s+data-ui-tooltip="[^"]+"\s+data-adasi-grid-nav="'.$kind.'"/', $html);
        }
        $this->assertStringContainsString('data-command-group="personal"', $html);
        $this->assertMatchesRegularExpression('/aria-pressed="false"[^>]*data-adasi-grid-bookmark/', $html);
        $this->assertMatchesRegularExpression('/aria-pressed="false"[^>]*data-adasi-grid-favorite/', $html);

        // Detail mini-toolbar omits Save & Exit, Save, Revert, Bookmark, and Favorite.
        $detailHtml = $this->renderGrid('command-bar variant="detail"');
        $this->assertStringNotContainsString('data-adasi-grid-save-exit', $detailHtml);
        $this->assertStringNotContainsString('data-adasi-grid-bookmark', $detailHtml);
        $this->assertStringNotContainsString('data-adasi-grid-favorite', $detailHtml);

        // Help dropdown in Flush Infor mode exposes Session Help, Keyboard Shortcuts, and About This Session.
        $this->assertStringContainsString('data-adasi-grid-page-help', $html);
        $this->assertStringContainsString('data-adasi-grid-shortcuts-trigger', $html);
        $this->assertStringContainsString('data-adasi-grid-about', $html);
        $this->assertStringContainsString('data-adasi-grid-autofit', $html);
        $this->assertStringContainsString('data-adasi-grid-reset-cols', $html);
        $this->assertStringContainsString('data-adasi-grid-csv-export', $html);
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

    public function test_initial_search_marks_find_active_and_escapes_value(): void
    {
        $html = $this->renderGrid('command-bar searchable search-name="q" initial-search="<b>001</b>"');

        $this->assertMatchesRegularExpression('/aria-haspopup="dialog"\s+aria-controls="poGrid-search"\s+aria-pressed="true"/', $html);
        $this->assertStringContainsString('data-adasi-search-dialog', $html);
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
        $this->assertSame(5, substr_count($html, 'role="menu"'), 'References, Actions, Export, Help, Settings');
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
        // In Flush mode, Find stays available via client-side Quick Find modal even without server `searchable`; scope inputs sit inside hidden host.
        $this->assertStringContainsString('data-adasi-grid-local-find="true"', $html);
        $this->assertStringContainsString('id="poGrid-search"', $html);
        $this->assertMatchesRegularExpression('/data-adasi-grid-find\s+data-adasi-grid-local-find="true"\s+hidden/', $html);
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
