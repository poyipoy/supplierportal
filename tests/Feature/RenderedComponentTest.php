<?php

namespace Tests\Feature;

use App\Http\Requests\LocalInvoice\StoreLocalInvoiceRequest;
use App\Models\LocalInvoiceDocument;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class RenderedComponentTest extends TestCase
{
    private function assertNoCompilerLeakage(string $html): void
    {
        $this->assertStringNotContainsString('@slot', $html, 'Blade compiler leaked @slot');
        $this->assertStringNotContainsString('@endslot', $html, 'Blade compiler leaked @endslot');
        $this->assertStringNotContainsString('<x-slot', $html, 'Blade compiler leaked <x-slot');
        $this->assertStringNotContainsString('</x-slot', $html, 'Blade compiler leaked </x-slot');
    }

    public function test_button_with_icon_renders_cleanly(): void
    {
        $html = Blade::render('<x-ui.button><x-ui.icon name="save" /> Save</x-ui.button>');

        $this->assertStringContainsString('Save', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_icon_button_accepts_stateful_visual_slot(): void
    {
        $html = Blade::render(<<<'BLADE'
<x-ui.icon-button icon="panel-left" label="Toggle navigation">
    <x-slot:visual>
        <x-ui.icon name="panel-left-open" />
        <span class="sidebar-toggle-label">Collapse navigation</span>
    </x-slot:visual>
</x-ui.icon-button>
BLADE);

        $this->assertStringContainsString('aria-label="Toggle navigation"', $html);
        $this->assertStringContainsString('Collapse navigation', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_button_variants_render_expected_border_and_background_contracts(): void
    {
        $primary = Blade::render('<x-ui.button variant="primary">Submit</x-ui.button>');
        $this->assertStringContainsString('ui-button--primary', $primary);
        $this->assertStringContainsString('tw:bg-button-primary', $primary);
        $this->assertStringContainsString('tw:text-button-primary-foreground', $primary);
        $this->assertStringContainsString('tw:border-transparent', $primary);

        $danger = Blade::render('<x-ui.button variant="danger">Delete</x-ui.button>');
        $this->assertStringContainsString('ui-button--danger', $danger);
        $this->assertStringContainsString('tw:bg-button-danger', $danger);
        $this->assertStringContainsString('tw:text-button-danger-foreground', $danger);
        $this->assertStringContainsString('tw:border-transparent', $danger);

        $success = Blade::render('<x-ui.button variant="success">Approve</x-ui.button>');
        $this->assertStringContainsString('ui-button--success', $success);
        $this->assertStringContainsString('tw:bg-button-success', $success);
        $this->assertStringContainsString('tw:text-button-success-foreground', $success);
        $this->assertStringContainsString('tw:border-transparent', $success);

        $warning = Blade::render('<x-ui.button variant="warning">Caution</x-ui.button>');
        $this->assertStringContainsString('ui-button--warning', $warning);
        $this->assertStringContainsString('tw:bg-button-warning', $warning);
        $this->assertStringContainsString('tw:text-button-warning-foreground', $warning);
        $this->assertStringContainsString('tw:border-transparent', $warning);

        $secondary = Blade::render('<x-ui.button variant="secondary">Draft</x-ui.button>');
        $this->assertStringContainsString('ui-button--secondary', $secondary);
        $this->assertStringContainsString('tw:border-outline-strong', $secondary);
        $this->assertStringContainsString('tw:bg-secondary-container', $secondary);
        $this->assertStringContainsString('tw:not-disabled:not-aria-disabled:hover:bg-surface-high', $secondary);
        $this->assertStringContainsString('tw:not-disabled:not-aria-disabled:active:bg-surface-container-highest', $secondary);

        $outline = Blade::render('<x-ui.button variant="outline">Action</x-ui.button>');
        $this->assertStringContainsString('ui-button--outline', $outline);
        $this->assertStringContainsString('tw:border-outline-strong', $outline);
        $this->assertStringContainsString('tw:bg-surface', $outline);
        $this->assertStringContainsString('tw:text-on-surface', $outline);

        $outlinePrimary = Blade::render('<x-ui.button variant="outline-primary">Review</x-ui.button>');
        $this->assertStringContainsString('ui-button--outline-primary', $outlinePrimary);
        $this->assertStringContainsString('tw:border-primary-text', $outlinePrimary);
        $this->assertStringContainsString('tw:bg-surface', $outlinePrimary);
        $this->assertStringContainsString('tw:text-primary-text', $outlinePrimary);

        $dangerOutline = Blade::render('<x-ui.button variant="danger-outline">Remove</x-ui.button>');
        $this->assertStringContainsString('ui-button--danger-outline', $dangerOutline);
        $this->assertStringContainsString('tw:border-error', $dangerOutline);
        $this->assertStringContainsString('tw:bg-surface', $dangerOutline);
        $this->assertStringContainsString('tw:text-error', $dangerOutline);

        $ghost = Blade::render('<x-ui.button variant="ghost">Cancel</x-ui.button>');
        $this->assertStringContainsString('ui-button--ghost', $ghost);
        $this->assertStringContainsString('tw:border-transparent', $ghost);
        $this->assertStringContainsString('tw:bg-transparent', $ghost);
        $this->assertStringContainsString('tw:text-on-surface-variant', $ghost);

        $large = Blade::render('<x-ui.button variant="primary" size="lg">Sign in</x-ui.button>');
        $this->assertStringContainsString('tw:min-h-[var(--ui-control-height-lg)]', $large);
    }

    public function test_disabled_and_loading_link_buttons_preserve_visual_state_and_keyboard_hint_access(): void
    {
        $plainDisabled = Blade::render('<x-ui.button href="/invoices/create" :disabled="true">Submit</x-ui.button>');
        $this->assertStringNotContainsString('href="/invoices/create"', $plainDisabled);
        $this->assertStringContainsString('role="link"', $plainDisabled);
        $this->assertStringContainsString('aria-disabled="true"', $plainDisabled);
        $this->assertStringContainsString('tabindex="-1"', $plainDisabled);
        $this->assertStringContainsString('tw:aria-disabled:opacity-50', $plainDisabled);
        $this->assertStringContainsString('tw:aria-disabled:cursor-not-allowed', $plainDisabled);
        $this->assertStringContainsString('tw:not-disabled:not-aria-disabled:hover:bg-button-primary-hover', $plainDisabled);

        $hintedDisabled = Blade::render('<x-ui.button href="/invoices/create" :disabled="true" title="Audit overdue" aria-describedby="supplierAuditInvoiceBlockMessage">Submit Invoice</x-ui.button>');
        $this->assertStringNotContainsString('href="/invoices/create"', $hintedDisabled);
        $this->assertStringContainsString('role="link"', $hintedDisabled);
        $this->assertStringContainsString('aria-disabled="true"', $hintedDisabled);
        $this->assertStringContainsString('tabindex="0"', $hintedDisabled);
        $this->assertStringNotContainsString('tabindex="-1"', $hintedDisabled);

        $loadingLink = Blade::render('<x-ui.button href="/invoices/create" :loading="true">Submit</x-ui.button>');
        $this->assertStringNotContainsString('href="/invoices/create"', $loadingLink);
        $this->assertStringContainsString('aria-disabled="true"', $loadingLink);
        $this->assertStringContainsString('aria-busy="true"', $loadingLink);

        $disabledIconPlain = Blade::render('<x-ui.icon-button href="/items/1" icon="eye" label="View" :disabled="true" />');
        $this->assertStringNotContainsString('href="/items/1"', $disabledIconPlain);
        $this->assertStringContainsString('role="link"', $disabledIconPlain);
        $this->assertStringContainsString('aria-disabled="true"', $disabledIconPlain);
        $this->assertStringContainsString('tabindex="-1"', $disabledIconPlain);
        $this->assertStringContainsString('tw:aria-disabled:opacity-50', $disabledIconPlain);

        $disabledIconHinted = Blade::render('<x-ui.icon-button href="/items/1" icon="eye" label="View" :disabled="true" aria-describedby="reason-1" />');
        $this->assertStringContainsString('aria-disabled="true"', $disabledIconHinted);
        $this->assertStringContainsString('tabindex="0"', $disabledIconHinted);

        // Explicit aria-disabled="true" on href links must also suppress navigation without duplicating attributes.
        $ariaDisabledLink = Blade::render('<x-ui.button href="/invoices/create" aria-disabled="true" title="Blocked">Submit</x-ui.button>');
        $this->assertStringNotContainsString('href="/invoices/create"', $ariaDisabledLink);
        $this->assertStringContainsString('role="link"', $ariaDisabledLink);
        $this->assertStringContainsString('tabindex="0"', $ariaDisabledLink);
        $this->assertSame(1, substr_count($ariaDisabledLink, 'aria-disabled="true"'));

        $noDuplicateAria = Blade::render('<x-ui.button href="/invoices/create" :disabled="true" aria-disabled="false" :loading="true" aria-busy="true">Submit</x-ui.button>');
        $this->assertSame(1, substr_count($noDuplicateAria, 'aria-disabled="true"'));
        $this->assertStringNotContainsString('aria-disabled="false"', $noDuplicateAria);
        $this->assertSame(1, substr_count($noDuplicateAria, 'aria-busy="true"'));

        // A <button> using aria-disabled="true" without :disabled stays keyboard-focusable (no native disabled attr).
        $ariaDisabledButton = Blade::render('<x-ui.button type="button" aria-disabled="true">Previous</x-ui.button>');
        $this->assertStringContainsString('aria-disabled="true"', $ariaDisabledButton);
        $this->assertDoesNotMatchRegularExpression('/<button\b[^>]*\sdisabled(?=[\s>])/', $ariaDisabledButton);

        // Disabled icon-button with an explicit title hint must not have that title shadowed by data-ui-tooltip="$label".
        $disabledIconTitled = Blade::render('<x-ui.icon-button href="/items/1" icon="eye" label="View" :disabled="true" title="Audit overdue" aria-disabled="true" />');
        $this->assertStringNotContainsString('href="/items/1"', $disabledIconTitled);
        $this->assertSame(1, substr_count($disabledIconTitled, 'aria-disabled="true"'));
        $this->assertStringContainsString('tabindex="0"', $disabledIconTitled);
        $this->assertStringContainsString('title="Audit overdue"', $disabledIconTitled);
        $this->assertStringNotContainsString('data-ui-tooltip="View"', $disabledIconTitled);
    }

    public function test_icon_button_variants_render_expected_contracts(): void
    {
        $outline = Blade::render('<x-ui.icon-button icon="search" label="Search" variant="outline" />');
        $this->assertStringContainsString('tw:border-outline-strong', $outline);
        $this->assertStringContainsString('tw:bg-surface', $outline);
        $this->assertStringContainsString('aria-label="Search"', $outline);

        $outlinePrimary = Blade::render('<x-ui.icon-button icon="eye" label="Open" variant="outline-primary" />');
        $this->assertStringContainsString('tw:border-primary-text', $outlinePrimary);
        $this->assertStringContainsString('tw:bg-surface', $outlinePrimary);

        $secondary = Blade::render('<x-ui.icon-button icon="filter" label="Filter" variant="secondary" />');
        $this->assertStringContainsString('tw:border-outline-strong', $secondary);
        $this->assertStringContainsString('tw:bg-secondary-container', $secondary);
        $this->assertStringContainsString('tw:not-disabled:not-aria-disabled:hover:bg-surface-high', $secondary);

        $danger = Blade::render('<x-ui.icon-button icon="trash" label="Delete" variant="danger" />');
        $this->assertStringContainsString('data-ui-icon-variant="danger"', $danger);
        $this->assertStringContainsString('tw:border-transparent', $danger);
        $this->assertStringContainsString('tw:bg-button-danger', $danger);
        $this->assertStringContainsString('tw:text-button-danger-foreground', $danger);

        $ghost = Blade::render('<x-ui.icon-button icon="x" label="Close" variant="ghost" />');
        $this->assertStringContainsString('data-ui-icon-variant="ghost"', $ghost);
        $this->assertStringContainsString('tw:border-transparent', $ghost);
        $this->assertStringContainsString('tw:bg-transparent', $ghost);

        foreach (['secondary-outline', 'warning-outline', 'success-outline', 'danger-outline'] as $variant) {
            $rendered = Blade::render('<x-ui.icon-button icon="check" label="Check" :variant="$variant" />', ['variant' => $variant]);
            $this->assertStringContainsString('tw:bg-surface', $rendered);
            foreach (['bg-white', 'slate-300', 'amber-50', 'emerald-50', 'red-50'] as $legacyClass) {
                $this->assertStringNotContainsString($legacyClass, $rendered);
            }
        }
    }

    public function test_page_header_with_actions_and_buttons_renders_cleanly(): void
    {
        $template = <<<'BLADE'
<x-ui.page-header title="Dashboard">
    <x-slot:actions>
        <x-ui.button variant="primary"><x-ui.icon name="plus" /> New</x-ui.button>
        <x-ui.button variant="secondary"><x-ui.icon name="download" /> Export</x-ui.button>
    </x-slot:actions>
</x-ui.page-header>
BLADE;

        $html = Blade::render($template);
        $this->assertStringContainsString('Dashboard', $html);
        $this->assertStringContainsString('New', $html);
        $this->assertStringContainsString('Export', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_data_table_with_toolbar_and_filters_renders_cleanly(): void
    {
        $template = <<<'BLADE'
<x-ui.data-table id="test-table">
    <x-slot:toolbar>
        <x-ui.button><x-ui.icon name="arrow-down" /> Download</x-ui.button>
    </x-slot:toolbar>
    <x-slot:filters>
        <select><option>Status</option></select>
    </x-slot:filters>
    <thead>
        <tr><th>ID</th></tr>
    </thead>
</x-ui.data-table>
BLADE;

        $html = Blade::render($template);
        $this->assertStringContainsString('Download', $html);
        $this->assertStringContainsString('Status', $html);
        $this->assertStringContainsString('test-table', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_searchable_select_search_field_has_an_id_without_becoming_a_submitted_value(): void
    {
        $html = Blade::render('<x-ui.searchable-select name="bank_select" id="bank_select" label="Bank" :options="[]" />');

        $this->assertStringContainsString('id="bank_select-search"', $html);
        $this->assertStringNotContainsString('name="bank_select-search"', $html);
        $this->assertStringContainsString('name="bank_select"', $html);
    }

    public function test_select_component_renders_accessible_attributes_and_optional_search_override(): void
    {
        $html = Blade::render('<x-ui.select name="currency" label="Currency" helper="Billing currency" :searchable="true" :options="[\'IDR\' => \'IDR\', \'USD\' => \'USD\']" value="USD" />');

        $this->assertNoCompilerLeakage($html);
        $this->assertStringContainsString('for="currency"', $html);
        $this->assertStringContainsString('id="currency"', $html);
        $this->assertStringContainsString('data-select-search="true"', $html);
        $this->assertStringContainsString('aria-describedby="currency-help"', $html);
        $this->assertStringContainsString('tw:cursor-pointer', $html);
        $this->assertStringContainsString('value="USD"', $html);

        $disabledSearch = Blade::render('<x-ui.select name="status" :searchable="false" :options="[\'open\' => \'Open\']" />');
        $this->assertStringContainsString('data-select-search="false"', $disabledSearch);

        $defaultSearch = Blade::render('<x-ui.select name="plain" :options="[\'a\' => \'A\']" />');
        $this->assertStringNotContainsString('data-select-search=', $defaultSearch);
    }

    public function test_searchable_select_wraps_long_digits_in_options_and_meets_wcag_controls(): void
    {
        $options = [[
            'value' => '1',
            'label' => 'PO-LOC-2026-000123456 · Rp 12.500.000.000 · PR: PR-LOC-2026-999999',
            'sublabel' => 'Date: 12 Nov 2026 · Account 1234567890123456',
            'badge' => 'OPEN',
            'badgeTone' => 'success',
        ]];

        $html = Blade::render('<x-ui.searchable-select name="local_purchase_order_id" id="local_purchase_order_id" label="Local PO" :options="$options" />', [
            'options' => $options,
        ]);

        $this->assertNoCompilerLeakage($html);
        $this->assertStringContainsString('tw:min-w-0', $html);
        $this->assertStringContainsString('popover="auto"', $html);
        $this->assertStringContainsString('data-adasi-searchable-select-popover', $html);
        $this->assertStringContainsString('ui-searchable-select__trigger', $html);
        $this->assertStringContainsString('ui-searchable-select__popover', $html);
        $this->assertStringContainsString('aria-autocomplete="list"', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('tw:z-dropdown', $html);
        $this->assertStringContainsString('tw:shadow-ui-2', $html);
        $this->assertStringContainsString('overflow-wrap: anywhere', $html);
        $this->assertStringContainsString('tw:flex-wrap', $html);
        $this->assertStringContainsString('tw:shrink-0', $html);
        $this->assertStringNotContainsString('<span
                    @click.stop="clear()"', $html);
        $this->assertStringContainsString('id="local_purchase_order_id-trigger"', $html);
        $this->assertStringContainsString('width: 24px; height: 24px;', $html);
        $this->assertStringContainsString('@mousedown.prevent', $html);
        $this->assertStringContainsString('tabindex="-1"', $html);
        $this->assertDoesNotMatchRegularExpression('/<span[^>]*@click\.stop="clear\(\)"[^>]*>/', $html);
    }

    public function test_multi_select_handles_long_digits_layout_and_wcag_listbox_contract(): void
    {
        $options = [[
            'value' => '101',
            'label' => 'GR-3WAY-2026-000123456789',
            'description' => 'Plat Baja SPCC 1.2mm Sheet Cold Rolled Coil Industrial Spec',
            'sublabel' => 'Date: 12 Nov 2026',
            'amount' => 1250000000.50,
            'qty' => 10000.25,
            'uom' => 'PCS',
            'receipt_amount' => 1250000000.50,
            'quantityLabel' => '10.000,25',
        ]];

        $html = Blade::render('<x-ui.multi-select name="goods_receipt_ids[]" id="goods_receipt_ids" label="Whole Goods Receipt (GR)" :options="$options" />', [
            'options' => $options,
        ]);

        $this->assertNoCompilerLeakage($html);
        $this->assertStringContainsString('id="goods_receipt_ids-label"', $html);
        $this->assertStringContainsString('id="goods_receipt_ids-trigger"', $html);
        $this->assertStringContainsString('aria-labelledby="goods_receipt_ids-label goods_receipt_ids-trigger"', $html);
        $this->assertStringContainsString('aria-controls="goods_receipt_ids-listbox"', $html);
        $this->assertStringContainsString('id="goods_receipt_ids-search"', $html);
        $this->assertStringNotContainsString('name="goods_receipt_ids-search"', $html);
        $this->assertStringContainsString('for="goods_receipt_ids-search"', $html);
        $this->assertStringContainsString(':aria-activedescendant=', $html);
        $this->assertStringContainsString('id="goods_receipt_ids-listbox"', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('aria-live="polite"', $html);
        $this->assertStringContainsString('tw:z-dropdown', $html);
        $this->assertStringContainsString('tw:shadow-ui-2', $html);
        $this->assertStringContainsString('overflow-wrap: anywhere', $html);
        $this->assertStringContainsString('tw:min-h-6', $html);
        $this->assertStringContainsString('tw:size-6', $html);
        $this->assertStringContainsString('width: 24px; height: 24px;', $html);
        $this->assertStringContainsString('@mousedown.prevent', $html);
        $this->assertStringContainsString('tabindex="-1"', $html);
        $this->assertStringContainsString('x-data="adasiMultiSelect"', $html);
        $this->assertStringContainsString("[data-option-index='\${this.highlightedIndex}']", file_get_contents(resource_path('js/alpine/ui-primitives.js')));
        $this->assertDoesNotMatchRegularExpression('/<span[^>]*@click\.stop="clearAll\(\)"[^>]*>/', $html);
        // Options list container owns role="listbox", not the popover wrapper containing the search input.
        $this->assertMatchesRegularExpression('/id="goods_receipt_ids-listbox"[^>]*x-ref="optionsList"[^>]*role="listbox"|x-ref="optionsList"[^>]*id="goods_receipt_ids-listbox"[^>]*role="listbox"/', $html);
    }

    public function test_modal_renders_cleanly(): void
    {
        $template = <<<'BLADE'
<x-ui.dialog name="test-dialog" title="Test Dialog">
    <p>Dialog Content</p>
    <x-slot:actions>
        <x-ui.button>Close</x-ui.button>
    </x-slot:actions>
</x-ui.dialog>
BLADE;

        $html = Blade::render($template);
        $this->assertStringContainsString('Test Dialog', $html);
        $this->assertStringContainsString('Dialog Content', $html);
        $this->assertStringContainsString('Close', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_drawer_renders_cleanly(): void
    {
        $template = <<<'BLADE'
<x-ui.drawer name="test-drawer" title="Test Drawer" position="end">
    <p>Drawer Content</p>
</x-ui.drawer>
BLADE;

        $html = Blade::render($template);
        $this->assertStringContainsString('Test Drawer', $html);
        $this->assertStringContainsString('Drawer Content', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_status_chip_renders_cleanly(): void
    {
        $html = Blade::render('<x-ui.status-chip status="success">Active</x-ui.status-chip>');
        $this->assertStringContainsString('Active', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_sidebar_item_renders_active_tooltip_and_trailing_state_cleanly(): void
    {
        $template = <<<'BLADE'
<x-ui.sidebar-item href="/requisitions" icon="clipboard-list" :active="true" label="Purchase Requisition">
    Purchase Requisition
    <x-slot:trailing><span class="chat-badge">7</span></x-slot:trailing>
</x-ui.sidebar-item>
BLADE;

        $html = Blade::render($template);

        $this->assertStringContainsString('aria-current="page"', $html);
        $this->assertStringContainsString('data-sidebar-tooltip', $html);
        $this->assertStringContainsString('data-ui-tooltip="Purchase Requisition"', $html);
        $this->assertStringContainsString('sidebar-link-icon', $html);
        $this->assertStringContainsString('chat-badge', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_sidebar_item_accessible_name_contains_its_visible_label(): void
    {
        // WCAG 2.5.3 Label in Name: voice-control users say what they see.
        $html = Blade::render('<x-ui.sidebar-item href="/s" icon="truck" label="Pengiriman dan Logistik">{{ "Pengiriman & Logistik" }}</x-ui.sidebar-item>');
        $this->assertStringContainsString('aria-label="Pengiriman &amp; Logistik"', $html);
        $this->assertStringContainsString('data-ui-tooltip="Pengiriman dan Logistik"', $html, 'the tooltip keeps the longer label');

        $kept = Blade::render('<x-ui.sidebar-item href="/r" icon="clipboard-list" label="Purchase Requisition list">Purchase Requisition</x-ui.sidebar-item>');
        $this->assertStringContainsString('aria-label="Purchase Requisition list"', $kept, 'a label that already contains the visible text is kept');

        $disabled = Blade::render('<x-ui.sidebar-item href="/i" icon="file-plus" label="Submit a new bill" :disabled="true" disabled-hint="Audit overdue">Invoice</x-ui.sidebar-item>');
        $this->assertStringContainsString('aria-label="Invoice. Audit overdue"', $disabled);
    }

    public function test_auth_views_render_without_compiler_leakage(): void
    {
        $views = [
            'auth.login',
            'auth.forgot-password',
            'auth.confirm-password',
            'auth.rate-limited',
        ];

        foreach ($views as $view) {
            $html = view($view, [
                'returnUrl' => '/dashboard',
                'returnLabel' => 'Return to Dashboard',
                'turnstileRequired' => false,
                'supportEmail' => 'support@example.test', 'subject' => 'Assistance', 'template' => 'Template', 'mailto' => 'mailto:support@example.test',
                'turnstileSiteKey' => null,
                'errors' => new ViewErrorBag,
            ])->render();

            $this->assertNoCompilerLeakage($html);
        }
    }

    public function test_local_invoice_filters_render_cleanly(): void
    {
        app()->setLocale('id');
        $user = User::factory()->make(['id' => 1, 'role' => 'finance']);
        $this->actingAs($user);

        $mockSupplier = User::factory()->make(['id' => 999, 'name' => 'PT Sumber Logam']);
        $mockSupplier->setRelation('supplier', new Supplier(['company_name' => 'PT Sumber Logam Mandiri']));

        $html = view('local-invoices.filters', [
            'suppliers' => collect([$mockSupplier]),
            'payments' => true,
        ])->render();

        $this->assertStringContainsString('Filter Lanjutan', $html);
        $this->assertStringContainsString('Kriteria Filter Lanjutan', $html);
        $this->assertStringContainsString('invoice-submitted-range', $html);
        $this->assertStringContainsString('invoice-due-range', $html);
        $this->assertStringContainsString('Organisasi Supplier', $html);
        $this->assertStringContainsString('PT Sumber Logam Mandiri', $html);
        $this->assertStringContainsString($mockSupplier->hash, $html);
        $this->assertStringContainsString('Hanya Jatuh Tempo', $html);
        $this->assertStringContainsString('Terapkan Filter', $html);
        $this->assertNoCompilerLeakage($html);

        // Verify supplier data isolation: supplier users cannot see supplier filter dropdown
        $supplierActor = User::factory()->make(['id' => 50, 'role' => 'supplier']);
        $this->actingAs($supplierActor);

        $supplierHtml = view('local-invoices.filters', [
            'suppliers' => collect([$mockSupplier]),
            'payments' => false,
        ])->render();

        $this->assertStringNotContainsString('Organisasi Supplier', $supplierHtml);
        $this->assertStringNotContainsString('invoice-supplier', $supplierHtml);
        $this->assertStringNotContainsString('PT Sumber Logam Mandiri', $supplierHtml);
        $this->assertNoCompilerLeakage($supplierHtml);
    }

    public function test_file_upload_single_mode_renders_ganti_berkas_and_omits_limit_reached_notice(): void
    {
        app()->setLocale('id');
        $html = Blade::render(<<<'BLADE'
<x-ui.file-upload
    name="import_file"
    id="prImportFile"
    label="Spreadsheet File"
    helper="XLSX, XLS, or CSV format; maximum 10 MB and up to 1,000 rows."
    accept=".xlsx,.xls,.csv"
/>
BLADE);

        $this->assertStringContainsString('Ganti Berkas', $html);
        $this->assertStringContainsString('<button', $html);
        $this->assertStringContainsString('type="button"', $html);
        $this->assertStringNotContainsString('role="button"', $html);
        $this->assertSame(1, preg_match_all('/aria-invalid/', $html));
        $this->assertMatchesRegularExpression('/<input\b[^>]*:aria-invalid=/s', $html);
        $this->assertStringNotContainsString('Batas maksimal 5 berkas tercapai', $html);
        $this->assertStringNotContainsString('Tambah Berkas', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_file_upload_multi_mode_renders_tambah_berkas_and_limit_reached_notice(): void
    {
        app()->setLocale('id');
        $html = Blade::render(<<<'BLADE'
<x-ui.file-upload
    name="invoice"
    id="file_invoice"
    label="Berkas Invoice Fisik / Asli"
    :multiple="true"
    :max-files="5"
/>
BLADE);

        $this->assertStringContainsString('Tambah Berkas', $html);
        $this->assertStringContainsString('Batas maksimal 5 berkas tercapai', $html);
        $this->assertStringNotContainsString('Ganti Berkas', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_store_local_invoice_request_messages_differentiates_single_vs_multi_upload(): void
    {
        app()->setLocale('id');
        $requestSingle = new StoreLocalInvoiceRequest;
        $requestSingle->files->set('invoice', UploadedFile::fake()->create('inv.pdf', 6000));
        $messagesSingle = $requestSingle->messages();

        $this->assertSame(
            __('local_invoice.validation.file_size', ['type' => __('local_invoice.labels.invoice')]),
            $messagesSingle['invoice.max']
        );

        $requestMulti = new StoreLocalInvoiceRequest;
        $requestMulti->files->set('invoice', [
            UploadedFile::fake()->create('inv1.pdf', 100),
            UploadedFile::fake()->create('inv2.pdf', 100),
        ]);
        $messagesMulti = $requestMulti->messages();

        $this->assertSame(
            __('local_invoice.validation.file_count', [
                'type' => __('local_invoice.labels.invoice'),
                'count' => LocalInvoiceDocument::maxFilesFor('invoice'),
            ]),
            $messagesMulti['invoice.max']
        );
        $this->assertSame(
            __('local_invoice.validation.file_size', ['type' => __('local_invoice.labels.invoice')]),
            $messagesMulti['invoice.*.max']
        );
    }

    public function test_data_table_loading_state_renders_structured_skeleton(): void
    {
        $html = Blade::render('<x-ui.data-table :loading="true" title="Purchase Orders" />');

        $this->assertStringContainsString('ui-data-table__skeleton', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('ui-skeleton', $html);
        $this->assertNoCompilerLeakage($html);
    }

    public function test_session_expired_modal_renders_accessible_alertdialog_and_reminder_bar_in_both_locales(): void
    {
        foreach (['en', 'id'] as $locale) {
            app()->setLocale($locale);
            $html = Blade::render('<x-ui.session-expired-modal />');

            $this->assertNoCompilerLeakage($html);
            $this->assertStringContainsString('role="alertdialog"', $html);
            $this->assertStringContainsString('aria-modal="true"', $html);
            $this->assertStringContainsString('aria-labelledby="adasi-session-expired-title"', $html);
            $this->assertStringContainsString('aria-describedby="adasi-session-expired-desc"', $html);
            $this->assertStringContainsString('role="status"', $html);
            $this->assertStringContainsString('role="alert"', $html);
            $this->assertStringContainsString('data-session-modal-reconnect', $html);
            $this->assertStringContainsString('data-session-modal-login', $html);
            $this->assertStringContainsString('data-session-modal-dismiss', $html);
            $this->assertStringContainsString('<svg', $html);
            $this->assertStringContainsString(__('security.session_modal.title', [], $locale), $html);
            $this->assertStringContainsString(__('security.session_modal.action_reconnect', [], $locale), $html);
            $this->assertStringContainsString(__('security.session_modal.action_sign_in', [], $locale), $html);
            $this->assertStringNotContainsString('—', $html);
        }
    }

    public function test_splitter_component_renders_accessible_separator_and_grip_markup(): void
    {
        $html = Blade::render('<x-ui.splitter controls="sidebar" :min="200" :max="420" :value="256" label="Resize sidebar" data-sidebar-splitter />');

        $this->assertNoCompilerLeakage($html);
        $this->assertStringContainsString('class="ui-splitter ui-focus-ring"', $html);
        $this->assertStringContainsString('role="separator"', $html);
        $this->assertStringContainsString('aria-orientation="vertical"', $html);
        $this->assertStringContainsString('aria-controls="sidebar"', $html);
        $this->assertStringContainsString('aria-valuemin="200"', $html);
        $this->assertStringContainsString('aria-valuemax="420"', $html);
        $this->assertStringContainsString('aria-valuenow="256"', $html);
        $this->assertStringContainsString('aria-label="Resize sidebar"', $html);
        $this->assertStringContainsString('data-sidebar-splitter', $html);
        $this->assertStringContainsString('ui-splitter__line', $html);
        $this->assertStringContainsString('ui-splitter__grip', $html);
    }

    public function test_inline_loader_component_renders_accessible_adasi_spinner_and_label(): void
    {
        $html = Blade::render('<x-ui.inline-loader id="test-loader" label="Loading custom data..." />');

        $this->assertNoCompilerLeakage($html);
        $this->assertStringContainsString('id="test-loader"', $html);
        $this->assertStringContainsString('ui-inline-loading', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('aria-live="polite"', $html);
        $this->assertStringContainsString('ui-dt-loading-pill__spinner', $html);
        $this->assertStringContainsString('ui-dt-loading-pill__arc', $html);
        $this->assertStringContainsString('Loading custom data...', $html);
        $this->assertStringNotContainsString('spinner-border', $html);
    }

    public function test_data_table_gives_table_an_accessible_name_from_title_or_scroll_label(): void
    {
        $titledHtml = Blade::render(<<<'BLADE'
<x-ui.data-table id="orders-table" title="Purchase Orders">
    <table>
        <thead><tr><th>Order</th></tr></thead>
    </table>
</x-ui.data-table>
BLADE);

        $this->assertStringContainsString('<h2 id="orders-table-title"', $titledHtml);
        $this->assertStringContainsString('aria-labelledby="orders-table-title"', $titledHtml);
        $this->assertNoCompilerLeakage($titledHtml);

        $scrollLabeledHtml = Blade::render(<<<'BLADE'
<x-ui.data-table scroll-label="Reference Rules">
    <table>
        <thead><tr><th>Rule</th></tr></thead>
    </table>
</x-ui.data-table>
BLADE);

        $this->assertStringContainsString('aria-label="Reference Rules"', $scrollLabeledHtml);

        $captionedHtml = Blade::render(<<<'BLADE'
<x-ui.data-table id="custom-table" title="Invoices">
    <table>
        <caption>Custom Caption</caption>
        <thead><tr><th>Number</th></tr></thead>
    </table>
</x-ui.data-table>
BLADE);

        $this->assertStringNotContainsString('aria-labelledby="custom-table-title"', $captionedHtml);
    }

    public function test_data_table_applies_sticky_class_with_cards_slot_and_compact_density_class(): void
    {
        $cardsStickyHtml = Blade::render(<<<'BLADE'
<x-ui.data-table title="Approvals" :sticky="true" density="compact" scroll-label="Approvals queue">
    <x-slot:cards>
        <div>Mobile card</div>
    </x-slot:cards>
    <table>
        <thead><tr><th>Document</th></tr></thead>
        <tbody><tr><td>DOC-001</td></tr></tbody>
    </table>
</x-ui.data-table>
BLADE);

        $this->assertNoCompilerLeakage($cardsStickyHtml);
        $this->assertStringContainsString('ui-table--compact', $cardsStickyHtml);
        $this->assertStringContainsString('ui-data-table__cards-container', $cardsStickyHtml);
        $this->assertStringContainsString('ui-data-table__scroll-frame', $cardsStickyHtml);
        $this->assertMatchesRegularExpression('/class="ui-data-table__scroll\b[^"]*\bui-table-sticky\b[^"]*"/', $cardsStickyHtml);
        $this->assertDoesNotMatchRegularExpression('/class="ui-data-table__scroll\b[^"]*\btw:overflow-x-auto\b[^"]*"/', $cardsStickyHtml);
        $this->assertStringContainsString('aria-label="Approvals queue"', $cardsStickyHtml);

        $cardsNonStickyHtml = Blade::render(<<<'BLADE'
<x-ui.data-table title="Approvals" :sticky="false">
    <x-slot:cards>
        <div>Mobile card</div>
    </x-slot:cards>
    <table>
        <thead><tr><th>Document</th></tr></thead>
        <tbody><tr><td>DOC-001</td></tr></tbody>
    </table>
</x-ui.data-table>
BLADE);

        $this->assertNoCompilerLeakage($cardsNonStickyHtml);
        $this->assertStringNotContainsString('ui-table-sticky', $cardsNonStickyHtml);
        $this->assertMatchesRegularExpression('/class="ui-data-table__scroll\b[^"]*\btw:overflow-x-auto\b[^"]*"/', $cardsNonStickyHtml);
    }

    public function test_textarea_supports_conditional_required_optional_label_and_helper_visibility(): void
    {
        $previousLocale = app()->getLocale();

        try {
            foreach (['en', 'id'] as $locale) {
                app()->setLocale($locale);

                $optionalLabel = __('ga.form.optional');
                $requiredWord = __('common.required');
                $remarksLabel = __('ga.form.remarks_label');
                $advanceHint = __('ga.form.advance_purpose_hint');

                $optionalHtml = Blade::render(<<<'BLADE'
<x-ui.textarea
    name="description"
    :label="__('ga.form.remarks_label')"
    :optional-label="__('ga.form.optional')"
    :helper="__('ga.form.advance_purpose_hint')"
    helper-when="isAdvance"
    :helper-visible="false"
    :required="false"
    required-when="isAdvance"
/>
BLADE);

                $this->assertNoCompilerLeakage($optionalHtml);
                $this->assertStringContainsString($remarksLabel, $optionalHtml);
                $this->assertStringContainsString('x-data="adasiConditionalField"', $optionalHtml);
                $this->assertStringContainsString('&quot;requiredWhenPath&quot;:&quot;isAdvance&quot;', $optionalHtml);
                $this->assertStringContainsString(':required="isRequired"', $optionalHtml);
                $this->assertStringContainsString(':aria-required="requiredAriaAttr"', $optionalHtml);

                $doc = new \DOMDocument;
                libxml_use_internal_errors(true);
                $doc->loadHTML('<?xml encoding="utf-8" ?>'.$optionalHtml);
                libxml_clear_errors();
                $xpath = new \DOMXPath($doc);

                $textarea = $xpath->query('//textarea[@id="description"]')->item(0);
                $this->assertInstanceOf(\DOMElement::class, $textarea);
                $this->assertFalse($textarea->hasAttribute('required'));
                $this->assertSame('false', $textarea->getAttribute('aria-required'));
                $this->assertStringNotContainsString('description-help', $textarea->getAttribute('aria-describedby'));

                $optSpan = $xpath->query('//label[@for="description"]//span[contains(normalize-space(.), "'.$optionalLabel.'")]')->item(0);
                $this->assertInstanceOf(\DOMElement::class, $optSpan);
                $this->assertStringNotContainsString('display: none', $optSpan->getAttribute('style'));
                $this->assertNotSame('true', $optSpan->getAttribute('aria-hidden'));

                $reqSr = $xpath->query('//label[@for="description"]//span[contains(@class, "tw:sr-only") and contains(normalize-space(.), "'.$requiredWord.'")]')->item(0);
                $this->assertInstanceOf(\DOMElement::class, $reqSr);
                $reqWrapper = $reqSr->parentNode;
                $this->assertInstanceOf(\DOMElement::class, $reqWrapper);
                $this->assertStringContainsString('display: none', $reqWrapper->getAttribute('style'));
                $this->assertSame('true', $reqWrapper->getAttribute('aria-hidden'));

                $starSpan = $xpath->query('.//span[contains(@class, "tw:text-error") and normalize-space(.)="*"]', $reqWrapper)->item(0);
                $this->assertInstanceOf(\DOMElement::class, $starSpan);
                $this->assertSame('true', $starSpan->getAttribute('aria-hidden'));

                $helperEl = $xpath->query('//p[@id="description-help"]')->item(0);
                $this->assertInstanceOf(\DOMElement::class, $helperEl);
                $this->assertSame($advanceHint, trim($helperEl->textContent));
                $this->assertStringContainsString('display: none', $helperEl->getAttribute('style'));

                $requiredHtml = Blade::render(<<<'BLADE'
<x-ui.textarea
    name="description"
    :label="__('ga.form.remarks_label')"
    :optional-label="__('ga.form.optional')"
    :helper="__('ga.form.advance_purpose_hint')"
    helper-when="isAdvance"
    :helper-visible="true"
    :required="true"
    required-when="isAdvance"
/>
BLADE);

                $this->assertNoCompilerLeakage($requiredHtml);

                $reqDoc = new \DOMDocument;
                libxml_use_internal_errors(true);
                $reqDoc->loadHTML('<?xml encoding="utf-8" ?>'.$requiredHtml);
                libxml_clear_errors();
                $reqXpath = new \DOMXPath($reqDoc);

                $reqTextarea = $reqXpath->query('//textarea[@id="description"]')->item(0);
                $this->assertInstanceOf(\DOMElement::class, $reqTextarea);
                $this->assertTrue($reqTextarea->hasAttribute('required'));
                $this->assertSame('true', $reqTextarea->getAttribute('aria-required'));
                $this->assertContains('description-help', preg_split('/\s+/', trim($reqTextarea->getAttribute('aria-describedby'))) ?: []);

                $hiddenOptSpan = $reqXpath->query('//label[@for="description"]//span[contains(normalize-space(.), "'.$optionalLabel.'")]')->item(0);
                $this->assertInstanceOf(\DOMElement::class, $hiddenOptSpan);
                $this->assertStringContainsString('display: none', $hiddenOptSpan->getAttribute('style'));
                $this->assertSame('true', $hiddenOptSpan->getAttribute('aria-hidden'));

                $visibleReqSr = $reqXpath->query('//label[@for="description"]//span[contains(@class, "tw:sr-only") and contains(normalize-space(.), "'.$requiredWord.'")]')->item(0);
                $this->assertInstanceOf(\DOMElement::class, $visibleReqSr);
                $visibleReqWrapper = $visibleReqSr->parentNode;
                $this->assertInstanceOf(\DOMElement::class, $visibleReqWrapper);
                $this->assertStringNotContainsString('display: none', $visibleReqWrapper->getAttribute('style'));
                $this->assertNotSame('true', $visibleReqWrapper->getAttribute('aria-hidden'));

                $visibleHelperEl = $reqXpath->query('//p[@id="description-help"]')->item(0);
                $this->assertInstanceOf(\DOMElement::class, $visibleHelperEl);
                $this->assertSame($advanceHint, trim($visibleHelperEl->textContent));
                $this->assertStringNotContainsString('display: none', $visibleHelperEl->getAttribute('style'));
            }
        } finally {
            app()->setLocale($previousLocale);
        }
    }
}
