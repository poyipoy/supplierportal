<?php

namespace Tests\Feature;

use Tests\TestCase;

class SidebarShellTest extends TestCase
{
    public function test_shell_preserves_stable_sidebar_contracts(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $sidebar = file_get_contents(resource_path('views/partials/sidebar.blade.php'));
        $navbar = file_get_contents(resource_path('views/partials/navbar.blade.php'));
        $sessionBar = file_get_contents(resource_path('views/partials/workspace-session-bar.blade.php'));

        $this->assertStringContainsString('localStorage.getItem(storageKey)', $layout);
        $this->assertStringContainsString("'adasi.sidebar.' + preferences.accountId", $layout);
        $this->assertStringContainsString('preferences.sidebarRevision', $layout);
        $this->assertSame(1, substr_count($layout, 'localStorage.getItem('));
        $this->assertStringContainsString('x-on:ui-sidebar-toggle.window', $layout);
        $this->assertStringContainsString('id="sidebarOverlay"', $layout);
        $this->assertStringContainsString('id="mainWrapper"', $layout);
        $this->assertStringContainsString('id="sidebar"', $sidebar);
        $this->assertStringContainsString('<search class="sidebar-control"', $sidebar);
        $this->assertStringNotContainsString('role="search"', $sidebar);
        $this->assertStringContainsString('id="sidebarMenuSearch"', $sidebar);
        $this->assertStringContainsString('sidebar-search__icon-btn', $sidebar);
        $this->assertStringContainsString('sidebar-search-empty', $sidebar);
        $this->assertStringContainsString('data-sidebar-search-live', $sidebar);
        $this->assertStringContainsString('brand-text sidebar-type-text', $sidebar);
        $this->assertStringContainsString('id="sidebarRailFlyoutHost"', $sidebar);
        $this->assertStringContainsString('data-sidebar-flyout-host', $sidebar);
        $this->assertStringContainsString('data-sidebar-flyout-arrow', $sidebar);
        $this->assertStringContainsString('x-ui.sidebar-group', $sidebar);
        $this->assertStringContainsString('navigation.search_menu', $sidebar);
        $this->assertStringContainsString('data-workspace-sidebar-toggle', $sessionBar);
        $this->assertStringContainsString('ui-sidebar-toggle', $sessionBar);
        $this->assertStringContainsString('name="menu"', $sessionBar);
        $this->assertStringContainsString('sidebar-toggle-icon--collapse', $navbar);
        $this->assertStringContainsString('sidebar-toggle-icon--expand', $navbar);
        $this->assertStringContainsString('sidebar-toggle--mobile', $navbar);
        $this->assertStringContainsString('sidebar-toggle--desktop-fallback', $navbar);
        $sidebarItem = file_get_contents(resource_path('views/components/ui/sidebar-item.blade.php'));
        $this->assertStringContainsString('data-sidebar-tooltip', $sidebarItem);
        $this->assertStringContainsString('sidebar-link-label sidebar-type-text', $sidebarItem);
        $this->assertStringContainsString('html_entity_decode', $sidebarItem);
        $this->assertStringContainsString('mb_strlen($visibleLabel)', $sidebarItem);
        $this->assertStringContainsString('--sidebar-type-steps:', $sidebarItem);
        $this->assertStringContainsString('x-bind:aria-expanded', $navbar);
        $this->assertStringContainsString('panel-left-close', $navbar);
        $this->assertStringContainsString('panel-left-open', $navbar);
    }

    public function test_shared_sidebar_keeps_every_role_and_accessible_unread_state(): void
    {
        $sidebar = file_get_contents(resource_path('views/partials/sidebar.blade.php'));
        $sidebarNode = file_get_contents(resource_path('views/partials/_sidebar_node.blade.php'));
        $registry = config('menu_registry.profiles', []);

        foreach (['admin', 'purchasing', 'finance', 'ga', 'qc', 'employee', 'supplier:import', 'supplier:local'] as $profileKey) {
            $this->assertArrayHasKey($profileKey, $registry, "Expected menu registry profile [{$profileKey}].");
        }

        $this->assertStringContainsString('partials._sidebar_node', $sidebar);
        $this->assertStringContainsString('navigation.unread_chats', $sidebarNode);
        $this->assertStringContainsString('closeMobileSidebar(false)', $sidebar);
    }

    public function test_preference_bootstrap_runs_before_vite_and_keeps_mobile_contracts_separate(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertLessThan(strpos($layout, "@vite(['resources/css/app.css', 'resources/js/app.js'])"), strpos($layout, 'const preferences = @js($preferenceFrontendPayload)'));
        $this->assertStringContainsString('root.dataset.theme = effective', $layout);
        $this->assertStringNotContainsString('dataset.bsTheme', $layout);
        $this->assertStringContainsString('root.dataset.shell = previewShellStyle ?? savedShellStyle', $layout);
        $this->assertStringContainsString('root.dataset.density = previewDensity ?? savedDensity', $layout);
        $this->assertStringContainsString('id="sidebarOverlay"', $layout);
    }

    public function test_shell_runtime_handles_persistence_responsive_state_and_focus(): void
    {
        $runtime = file_get_contents(resource_path('js/app.js'));

        $this->assertStringContainsString("matchMedia('(min-width: 992px)')", $runtime);
        $this->assertStringContainsString('AdasiSidebarPreferences?.read()', $runtime);
        $this->assertStringContainsString('AdasiSidebarPreferences?.write(this.desktopCollapsed)', $runtime);
        $this->assertStringContainsString('syncSidebarTooltips()', $runtime);
        $this->assertStringContainsString('sidebarReturnFocus', $runtime);
        $this->assertStringContainsString('syncMobileSidebarDrawerModality', $runtime);
        $this->assertStringNotContainsString('trapSidebarFocus', $runtime);
        $this->assertStringNotContainsString('trapSidebarFocus', file_get_contents(resource_path('views/layouts/app.blade.php')));
        $sidebarMarkup = file_get_contents(resource_path('views/partials/sidebar.blade.php'));
        $this->assertStringContainsString("x-bind:role=\"(!viewportIsDesktop && mobileOpen) ? 'dialog' : null\"", $sidebarMarkup);
        $this->assertStringContainsString("x-bind:aria-modal=\"(!viewportIsDesktop && mobileOpen) ? 'true' : null\"", $sidebarMarkup);
        $this->assertStringContainsString("document.querySelector('.sidebar-toggle--mobile')", $runtime);
        $this->assertStringContainsString('dataset.sidebarMotionReady', $runtime);
        $this->assertStringContainsString('document.documentElement.dataset.sidebarCollapsed', $runtime);
        $this->assertStringContainsString('activateSidebarSearch()', $runtime);
        $this->assertStringContainsString('filterSidebarMenu()', $runtime);
        $this->assertStringContainsString('clearMenuSearch(', $runtime);
        $this->assertStringContainsString('bindSidebarTree', $runtime);
        $this->assertStringContainsString('initSidebarTree()', $runtime);
    }

    public function test_sidebar_styles_keep_compact_dimensions_and_reduced_motion_support(): void
    {
        $styles = file_get_contents(resource_path('css/app.css'));

        $this->assertStringContainsString('--sidebar-width: 256px', $styles);
        $this->assertStringContainsString('--sidebar-width-collapsed: 64px', $styles);
        $this->assertStringContainsString('--sidebar-rail-center: 32px', $styles);
        $this->assertStringContainsString('--topbar-height: 44px', $styles);
        $this->assertStringContainsString('--topbar-height: 52px', $styles);
        $this->assertStringContainsString('--ui-motion-sidebar: 280ms', $styles);
        $this->assertStringContainsString('--ui-motion-sidebar-fade: 160ms', $styles);
        $this->assertStringContainsString('--ui-motion-sidebar-icon: 140ms', $styles);
        $this->assertStringContainsString('--ui-motion-sidebar-text: 180ms', $styles);
        $this->assertStringContainsString('--ui-easing-sidebar: cubic-bezier(.22, .61, .36, 1)', $styles);
        $this->assertStringContainsString('--ui-sidebar-motion-duration: 0ms', $styles);
        $this->assertStringContainsString('--ui-sidebar-motion-text-duration: 0ms', $styles);
        $this->assertStringContainsString('@media (max-width: 991.98px)', $styles);
        $this->assertStringContainsString('.sidebar-control', $styles);
        $this->assertStringContainsString('min-height: 44px', $styles);
        $this->assertStringContainsString('.sidebar-search', $styles);
        $this->assertStringContainsString('.sidebar-search__input', $styles);
        $this->assertStringContainsString('.sidebar-search-empty', $styles);
        $this->assertStringContainsString('height: 2.625rem', $styles);
        $this->assertStringContainsString('.sidebar-heading::after', $styles);
        $this->assertStringContainsString('.sidebar-type-text', $styles);
        $this->assertStringContainsString('clip-path var(--ui-sidebar-motion-text-duration) steps(var(--sidebar-type-steps), end)', $styles);
        $this->assertStringContainsString('clip-path: inset(0 100% 0 0)', $styles);
        $this->assertStringContainsString('transition-delay: 0s, var(--ui-sidebar-motion-text-duration)', $styles);
        $this->assertStringContainsString('inset-inline-start: calc(var(--sidebar-rail-center)', $styles);
        $this->assertStringContainsString('opacity var(--ui-sidebar-motion-icon-duration)', $styles);
        $this->assertStringContainsString('pointer-events: none', $styles);
        $this->assertStringNotContainsString("html[data-sidebar-collapsed=\"true\"] .sidebar .sidebar-link-label {\n        display: none;", $styles);
        $this->assertStringNotContainsString('.sidebar.collapsed', $styles);
        $this->assertStringNotContainsString('.main-wrapper.expanded', $styles);
        $this->assertStringNotContainsString('font-size var(--ui-sidebar-motion', $styles);
        $this->assertStringNotContainsString('gap var(--ui-sidebar-motion-duration)', $styles);
        $this->assertStringNotContainsString('padding var(--ui-sidebar-motion-duration)', $styles);
        $this->assertStringNotContainsString('margin-inline var(--ui-sidebar-motion-duration)', $styles);
        $this->assertDoesNotMatchRegularExpression('/\.sidebar-type-text\s*\{[^}]*opacity:/s', $styles);
        $this->assertDoesNotMatchRegularExpression('/\.sidebar-type-text\s*\{[^}]*transform:/s', $styles);
        $this->assertStringNotContainsString('@keyframes sidebar-type', $styles);
        $this->assertStringContainsString('.sidebar-toggle--mobile', $styles);
        $this->assertStringContainsString('.sidebar-toggle--desktop-fallback', $styles);
        $this->assertStringContainsString('.sidebar-nav-tooltip', $styles);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $styles);
        $this->assertStringContainsString('html[data-sidebar-collapsed="true"]', $styles);
        $this->assertStringContainsString('transform: translate3d(0, 0, 0);', $styles);
        $this->assertStringContainsString('backface-visibility: hidden;', $styles);
        $this->assertMatchesRegularExpression('/\.sidebar\s*\{[^}]*overflow-x:\s*clip;/s', $styles);
        $this->assertMatchesRegularExpression('/\.sidebar-splitter\s*\{[^}]*position:\s*fixed;[^}]*inset-inline-start:\s*calc\(var\(--sidebar-width\)\s*-\s*0\.5rem\s*-\s*0\.5px\);/s', $styles);
        $this->assertStringContainsString('html[data-sidebar-collapsed="true"] .sidebar-splitter', $styles);
        $this->assertStringContainsString('.ui-splitter', $styles);
        $this->assertStringContainsString('.sidebar-splitter', $styles);
        $this->assertStringContainsString('.sidebar-splitter[data-sidebar-edge="right"]', $styles);
        $this->assertStringContainsString('cursor: ew-resize;', $styles);
        $this->assertStringContainsString('--sidebar-scrollbar-offset: 0.5rem;', $styles);
        $this->assertStringContainsString('margin-inline-end: var(--sidebar-scrollbar-offset);', $styles);
        $this->assertStringContainsString('scrollbar-width: none;', $styles);
        $this->assertStringContainsString('@supports not (scrollbar-color: auto)', $styles);
        $this->assertStringContainsString('z-index: 30;', $styles);
        $this->assertStringContainsString('html[data-sidebar-resizing="true"] .sidebar > :not(.sidebar-splitter)', $styles);
        $this->assertStringContainsString('html[data-sidebar-resizing="true"]', $styles);
        $this->assertStringContainsString('overflow-x: clip;', $styles);
        $this->assertStringNotContainsString('data-sidebar-hover-peek', $styles);
        $this->assertStringContainsString('.sidebar-tree__trigger--l1', $styles);
        $this->assertStringContainsString('.sidebar-tree__trigger--l2', $styles);
        $this->assertStringContainsString('.sidebar-flyout-host', $styles);
        $this->assertStringContainsString('.sidebar-flyout-panel', $styles);
        $this->assertStringContainsString('.sidebar-search-mark', $styles);
    }

    public function test_sidebar_includes_reusable_splitter_and_width_persistence(): void
    {
        $sidebar = file_get_contents(resource_path('views/partials/sidebar.blade.php'));
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $runtime = file_get_contents(resource_path('js/app.js'));

        $this->assertStringContainsString('<x-ui.splitter', $sidebar);
        $this->assertStringContainsString('data-sidebar-splitter', $sidebar);
        $this->assertStringContainsString('data-sidebar-resize-live', $sidebar);
        $this->assertStringContainsString('data-collapsed-text', $sidebar);
        $this->assertStringNotContainsString('onSidebarPointerEnter', $sidebar);
        $this->assertStringNotContainsString('onSidebarPointerLeave', $sidebar);
        $this->assertStringContainsString('readWidth', $layout);
        $this->assertStringContainsString('writeWidth', $layout);
        $this->assertStringContainsString('bindSidebarSplitter', $runtime);
        $this->assertStringContainsString('initSidebarSplitter()', $runtime);
        $this->assertStringNotContainsString('onSidebarPointerEnter', $runtime);
        $this->assertStringNotContainsString('sidebarHoverPeek', $runtime);
    }
}
