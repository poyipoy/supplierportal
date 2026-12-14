<?php

namespace Tests\Feature\Ui;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Infor LN record workspace (detail pages): top pane of record fields, horizontal splitter,
 * bottom pane of satellite tabs. Flush gets the split hooks; the card branch stacks the panes.
 */
class RecordWorkspaceComponentTest extends TestCase
{
    private function renderWorkspace(): string
    {
        return Blade::render(<<<'BLADE'
            <x-ui.record-workspace
                id="po-ws"
                storage-key="purchasing.po"
                :top-tabs="[['id' => 'po-order', 'label' => 'Order'], ['id' => 'po-commercial', 'label' => 'Commercial']]"
                top-active="po-order"
                :bottom-tabs="[['id' => 'po-lines', 'label' => 'Lines', 'count' => 3], ['id' => 'po-timeline', 'label' => 'Timeline']]"
                bottom-active="po-lines"
            >
                <x-slot:header><x-ui.page-header title="PO/11/2026/024" /></x-slot:header>
                <x-ui.record-pane id="po-order" :active="true">
                    <x-ui.record-columns :count="2">
                        <x-ui.record-fields title="General">
                            <x-ui.record-field label="Supplier" value="PT. Posco Indonesia" />
                            <x-ui.record-field label="Notes" />
                        </x-ui.record-fields>
                        <x-ui.record-fields title="Control">
                            <x-ui.record-field label="Total" :numeric="true">IDR 1.000</x-ui.record-field>
                        </x-ui.record-fields>
                    </x-ui.record-columns>
                </x-ui.record-pane>
                <x-ui.record-pane id="po-commercial">Rates</x-ui.record-pane>
                <x-slot:bottom>
                    <x-ui.record-pane id="po-lines" :active="true" :fill="true">Lines grid</x-ui.record-pane>
                    <x-ui.record-pane id="po-timeline">Timeline</x-ui.record-pane>
                </x-slot:bottom>
            </x-ui.record-workspace>
            BLADE);
    }

    public function test_flush_branch_renders_split_workspace_contract(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        $html = $this->renderWorkspace();

        $this->assertStringNotContainsString('<x-slot', $html);
        $this->assertSame(1, substr_count($html, '<h1'), 'exactly one h1 from the session band');
        $this->assertStringContainsString('data-record-workspace', $html);
        $this->assertStringContainsString('data-record-key="purchasing.po"', $html);
        $this->assertStringContainsString('data-record-variant="split"', $html);
        $this->assertStringContainsString('class="ui-record-ws ui-flush-edge"', $html);
        $this->assertStringContainsString('id="po-ws-top"', $html);
        $this->assertStringContainsString('id="po-ws-bottom"', $html);

        // Splitter: accessible separator controlling the top pane.
        $this->assertStringContainsString('role="separator"', $html);
        $this->assertStringContainsString('aria-orientation="horizontal"', $html);
        $this->assertStringContainsString('aria-controls="po-ws-top"', $html);
        $this->assertStringContainsString('data-record-splitter', $html);

        // Two tablists (header + satellite), panes wired to their triggers.
        $this->assertSame(2, substr_count($html, 'role="tablist"'));
        $this->assertStringContainsString('id="po-lines-tab"', $html);
        $this->assertStringContainsString('aria-controls="po-lines"', $html);
        $this->assertMatchesRegularExpression('/id="po-lines"\s+role="tabpanel"\s+aria-labelledby="po-lines-tab"/', $html);
        $this->assertMatchesRegularExpression('/id="po-commercial"[^>]*hidden/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="po-order"[^>]*hidden/', $html);
        $this->assertStringContainsString('data-record-fill-pane', $html);

        // Fields: dl/dt/dd rows, numeric class, accessible empty value.
        $this->assertStringContainsString('<dl class="ui-record-fields">', $html);
        $this->assertStringContainsString('<dt class="ui-record-field__label">Supplier</dt>', $html);
        $this->assertStringContainsString('PT. Posco Indonesia', $html);
        $this->assertStringContainsString('ui-tabular-nums', $html);
        $this->assertStringContainsString(__('common.record_workspace.empty_value'), $html);
        $this->assertStringContainsString('ui-record-columns--2', $html);
    }

    public function test_card_branch_stacks_panes_without_splitter_or_flush_hooks(): void
    {
        config(['ui.flush_layout.enabled' => false]);
        $html = $this->renderWorkspace();

        $this->assertStringContainsString('data-record-workspace', $html);
        $this->assertStringNotContainsString('role="separator"', $html);
        $this->assertStringNotContainsString('ui-record-ws__top', $html);
        $this->assertStringNotContainsString('ui-record-field__label', $html);
        $this->assertStringContainsString('role="tabpanel"', $html);
        $this->assertStringContainsString('Lines grid', $html);
    }

    public function test_single_variant_has_no_bottom_pane(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        $html = Blade::render('<x-ui.record-workspace id="note" variant="single"><p>Body</p><x-slot:bottom>Ignored</x-slot:bottom></x-ui.record-workspace>');

        $this->assertStringContainsString('data-record-variant="single"', $html);
        $this->assertStringNotContainsString('data-record-bottom', $html);
        $this->assertStringNotContainsString('role="separator"', $html);
        $this->assertStringNotContainsString('Ignored', $html);
    }
}
