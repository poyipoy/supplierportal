<?php

namespace Tests\Feature\Ui;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Verifies P1.4: <x-ui.page-header>, <x-ui.grid-page-title>, and <x-ui.action-bar>
 * in both flush (flag on) and legacy card (flag off) modes.
 */
class SessionBandTest extends TestCase
{
    public function test_page_header_renders_compact_session_band_with_single_h1_record_nav_and_menu_when_flush(): void
    {
        config(['ui.flush_layout.enabled' => true]);

        $template = <<<'BLADE'
<x-ui.page-header
    eyebrow="Purchase Order"
    title="PO/12/2026/001"
    description="Summary for supplier delivery tracking."
    :breadcrumbs="[['label' => 'Orders', 'url' => '/purchasing/purchase-orders'], ['label' => 'PO/12/2026/001']]"
    :record-nav="['prev' => '/purchasing/purchase-orders/prev', 'next' => '/purchasing/purchase-orders/next', 'position' => 2, 'total' => 5]"
    menu-id="po-actions-menu"
>
    <x-slot:status>
        <x-ui.status-chip tone="info" label="Active" />
    </x-slot:status>
    <x-slot:actions>
        <x-ui.button variant="primary" size="sm">Approve</x-ui.button>
    </x-slot:actions>
    <x-slot:menu>
        <x-ui.grid-command-item href="/purchasing/purchase-orders/print" icon="printer">Print PDF</x-ui.grid-command-item>
        <x-ui.grid-command-item modal="cancelPoModal" icon="ban">Cancel PO…</x-ui.grid-command-item>
    </x-slot:menu>
</x-ui.page-header>
BLADE;

        $html = Blade::render($template);

        $this->assertSame(1, preg_match_all('/<h1\b/', $html));
        $this->assertStringContainsString('ui-session-band', $html);
        $this->assertStringContainsString('ui-flush-edge', $html);
        $this->assertStringContainsString('ui-session-band__eyebrow', $html);
        $this->assertStringContainsString('data-record-nav="prev"', $html);
        $this->assertStringContainsString('data-workspace-detail-switch="true"', $html);
        $this->assertStringContainsString('aria-label="'.__('navigation.record_nav.label').'"', $html);
        $this->assertStringContainsString('data-page-header-menu', $html);
        $this->assertStringContainsString('id="po-actions-menu"', $html);
        $this->assertStringContainsString('aria-haspopup="menu"', $html);
        $this->assertStringContainsString('role="menu"', $html);
        $this->assertStringContainsString('Print PDF', $html);
        $this->assertStringContainsString('Cancel PO…', $html);
        // Trigger button must merge menu-trigger into a single class attribute (never duplicate class=).
        $this->assertSame(1, preg_match('/<button\b[^>]*id="po-actions-menu-trigger"[^>]*>/', $html, $btnMatch));
        $this->assertSame(1, preg_match_all('/\bclass="/', $btnMatch[0]));
        $this->assertStringContainsString('ui-ag-command', $btnMatch[0]);
        $this->assertStringContainsString('ui-session-band__menu-trigger', $btnMatch[0]);
        // Outside workspace embed, breadcrumbs stay visible.
        $this->assertStringContainsString('Orders', $html);
    }

    public function test_page_header_hides_breadcrumbs_only_inside_workspace_embed_when_flush(): void
    {
        config(['ui.flush_layout.enabled' => true]);

        $template = <<<'BLADE'
<x-ui.page-header
    title="PO/12/2026/001"
    :breadcrumbs="[['label' => 'Orders', 'url' => '/purchasing/purchase-orders'], ['label' => 'PO/12/2026/001']]"
/>
BLADE;

        View::share('isWorkspaceEmbed', true);
        try {
            $embeddedHtml = Blade::render($template);
        } finally {
            View::share('isWorkspaceEmbed', false);
        }
        $this->assertStringNotContainsString('/purchasing/purchase-orders', $embeddedHtml);

        $topLevelHtml = Blade::render($template);
        $this->assertStringContainsString('/purchasing/purchase-orders', $topLevelHtml);
    }

    public function test_page_header_flag_off_keeps_legacy_markup_without_session_band_classes(): void
    {
        config(['ui.flush_layout.enabled' => false]);

        $template = <<<'BLADE'
<x-ui.page-header
    eyebrow="Purchase Order"
    title="PO/12/2026/001"
    :breadcrumbs="[['label' => 'Orders', 'url' => '/purchasing/purchase-orders'], ['label' => 'PO/12/2026/001']]"
>
    <x-slot:actions>
        <x-ui.button variant="outline" size="sm">Back</x-ui.button>
    </x-slot:actions>
</x-ui.page-header>
BLADE;

        View::share('isWorkspaceEmbed', true);
        try {
            $html = Blade::render($template);
        } finally {
            View::share('isWorkspaceEmbed', false);
        }

        $this->assertStringNotContainsString('ui-session-band', $html);
        $this->assertStringNotContainsString('ui-flush-edge', $html);
        $this->assertStringNotContainsString('data-page-header-menu', $html);
        $this->assertStringContainsString('tw:text-xl tw:shell:text-2xl', $html);
        $this->assertStringContainsString('/purchasing/purchase-orders', $html);
    }

    public function test_page_header_menu_still_renders_actions_when_flag_off_so_rollback_never_hides_commands(): void
    {
        config(['ui.flush_layout.enabled' => false]);

        $template = <<<'BLADE'
<x-ui.page-header title="PO/12/2026/001" menu-id="po-actions-fallback">
    <x-slot:menu>
        <x-ui.grid-command-item href="/print">Print</x-ui.grid-command-item>
    </x-slot:menu>
</x-ui.page-header>
BLADE;

        $html = Blade::render($template);

        $this->assertStringContainsString('data-page-header-menu', $html);
        $this->assertStringContainsString('id="po-actions-fallback"', $html);
        $this->assertStringContainsString('Print', $html);
    }

    public function test_grid_page_title_and_action_bar_branch_cleanly_per_surface_flag(): void
    {
        config(['ui.flush_layout.enabled' => true]);
        View::share('isWorkspaceEmbed', false);
        $flushTitle = Blade::render('<x-ui.grid-page-title title="Purchase Orders" />');
        View::share('isWorkspaceEmbed', true);
        try {
            $embedTitle = Blade::render('<x-ui.grid-page-title title="Purchase Orders" />');
        } finally {
            View::share('isWorkspaceEmbed', false);
        }
        $flushBar = Blade::render('<x-ui.action-bar><x-ui.button>Save</x-ui.button></x-ui.action-bar>');

        $this->assertStringContainsString('ui-session-band', $flushTitle);
        $this->assertStringContainsString('tw:sr-only', $embedTitle);
        $this->assertStringContainsString('ui-action-bar--flush', $flushBar);
        $this->assertStringContainsString('ui-action-bar--sticky', $flushBar);
        // Flush sticky positioning is gated by CSS @media (min-height: 40rem) for WCAG 2.4.11 reflow safety.
        $this->assertStringNotContainsString('tw:sticky', $flushBar);
        $this->assertStringNotContainsString('tw:rounded-ui-md', $flushBar);

        config(['ui.flush_layout.enabled' => false]);
        $cardTitle = Blade::render('<x-ui.grid-page-title title="Purchase Orders" />');
        $cardBar = Blade::render('<x-ui.action-bar><x-ui.button>Save</x-ui.button></x-ui.action-bar>');

        $this->assertStringNotContainsString('ui-session-band', $cardTitle);
        $this->assertStringContainsString('tw:text-ui-lg', $cardTitle);
        $this->assertStringNotContainsString('ui-action-bar--flush', $cardBar);
        $this->assertStringContainsString('tw:sticky tw:bottom-3', $cardBar);
        $this->assertStringContainsString('tw:rounded-ui-md tw:border tw:border-outline', $cardBar);
    }
}
