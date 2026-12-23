<?php

namespace Tests\Feature\Ui;

use App\Models\LocalPurchaseOrder;
use App\Models\PurchaseOrder;
use App\Support\Ui\ServerTabNav;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Verifies every shared x-ui.* surface component in both flush (flag on) and
 * legacy card (flag off) modes so rollback stays exact and flush stays chrome-free.
 */
class FlushSurfaceComponentsTest extends TestCase
{
    public function test_shared_components_branch_cleanly_between_flush_and_card_modes(): void
    {
        $cases = [
            'card' => [
                'blade' => '<x-ui.card title="Details">Body</x-ui.card>',
                'flush_has' => ['ui-surface--flush', 'ui-flush-edge', 'ui-surface__band'],
                'flush_lacks' => ['tw:rounded-ui-md', 'tw:shadow-ui-surface'],
                'card_has' => ['tw:rounded-ui-md', 'tw:border-outline', 'tw:shadow-ui-surface'],
                'card_lacks' => ['ui-surface--flush'],
            ],
            'card_inset' => [
                'blade' => '<x-ui.card variant="inset" title="Nested">Body</x-ui.card>',
                'flush_has' => ['ui-surface--flush', 'ui-surface--inset'],
                'flush_lacks' => ['ui-flush-edge'],
                'card_has' => ['tw:rounded-ui-md'],
                'card_lacks' => ['ui-surface--inset'],
            ],
            'form_section' => [
                'blade' => '<x-ui.form-section title="General">Fields</x-ui.form-section>',
                'flush_has' => ['ui-surface--flush', 'ui-flush-edge', 'ui-surface__band'],
                'flush_lacks' => ['tw:rounded-ui-md', 'tw:shadow-ui-surface'],
                'card_has' => ['tw:rounded-ui-md', 'tw:shadow-ui-surface'],
                'card_lacks' => ['ui-surface--flush'],
            ],
            'alert_band' => [
                'blade' => '<x-ui.alert tone="info" :band="true">Notice</x-ui.alert>',
                'flush_has' => ['ui-alert--band', 'ui-flush-edge'],
                'flush_lacks' => ['tw:rounded-ui-md'],
                'card_has' => ['tw:rounded-ui-md'],
                'card_lacks' => ['ui-alert--band'],
            ],
            'alert_inline' => [
                'blade' => '<x-ui.alert tone="warning">Inline warning</x-ui.alert>',
                'flush_has' => ['tw:rounded-ui-md'],
                'flush_lacks' => ['ui-alert--band'],
                'card_has' => ['tw:rounded-ui-md'],
                'card_lacks' => ['ui-alert--band'],
            ],
            'metric_card' => [
                'blade' => '<x-ui.metric-card label="Open" value="12" icon="file-text" :active="true" />',
                'flush_has' => ['ui-metric-card--flush', 'is-active', 'aria-current="true"'],
                'flush_lacks' => ['tw:rounded-ui-md', 'tw:shadow-ui-surface'],
                'card_has' => ['tw:rounded-ui-md', 'tw:shadow-ui-surface'],
                'card_lacks' => ['ui-metric-card--flush'],
            ],
            'tab_list' => [
                'blade' => '<x-ui.tab-list label="Tabs" active="a" :tabs="[[\'id\' => \'a\', \'label\' => \'A\', \'count\' => 3], [\'id\' => \'b\', \'label\' => \'B\']]" />',
                'flush_has' => ['ui-tab-strip', 'ui-flush-edge', 'tw:min-h-[2.5rem]', 'tw:border-b-2', 'tw:text-[0.875rem]', 'ui-tab-strip__count--neutral', 'ui-tab-strip__count--selected'],
                'flush_lacks' => ['tw:bg-surface-container', 'tw:border-b-[2.5px]', 'tw:rounded-full'],
                'card_has' => ['tw:bg-surface-container', 'tw:text-ui-xs'],
                'card_lacks' => ['ui-tab-strip', 'tw:border-b-2'],
            ],
            'server_tab_nav' => [
                'blade' => '<x-ui.server-tab-nav label="Queue"><a href="#a" class="{{ \App\Support\Ui\ServerTabNav::linkClass(\'tw:text-ui-xs\') }}" aria-current="page">All <span class="{{ \App\Support\Ui\ServerTabNav::countClass(\'tw:px-1.5 tw:py-0.5 tw:text-ui-xs\') }}">1</span></a></x-ui.server-tab-nav>',
                'flush_has' => ['ui-server-tab-nav', 'ui-flush-edge', 'tw:min-h-[2.5rem]', 'tw:border-b-2', 'tw:text-[0.875rem]', 'ui-tab-strip__count--selected'],
                'flush_lacks' => ['tw:bg-surface-container', 'tw:border-b-[2.5px]', 'tw:rounded-full'],
                'card_has' => ['tw:bg-surface-container', 'tw:text-ui-xs'],
                'card_lacks' => ['ui-server-tab-nav', 'tw:border-b-2'],
            ],
        ];

        foreach ($cases as $name => $case) {
            config(['ui.flush_layout.enabled' => true]);
            $flushHtml = Blade::render($case['blade']);
            foreach ($case['flush_has'] as $needle) {
                $this->assertStringContainsString($needle, $flushHtml, "[{$name}:flush] missing {$needle}");
            }
            foreach ($case['flush_lacks'] as $needle) {
                $this->assertStringNotContainsString($needle, $flushHtml, "[{$name}:flush] should not contain {$needle}");
            }

            config(['ui.flush_layout.enabled' => false]);
            $cardHtml = Blade::render($case['blade']);
            foreach ($case['card_has'] as $needle) {
                $this->assertStringContainsString($needle, $cardHtml, "[{$name}:card] missing {$needle}");
            }
            foreach ($case['card_lacks'] as $needle) {
                $this->assertStringNotContainsString($needle, $cardHtml, "[{$name}:card] should not contain {$needle}");
            }
        }
    }

    public function test_master_invoices_and_mmt_satellite_navs_branch_between_flush_and_card_modes(): void
    {
        $masterData = [
            'paymentStatus' => 'UNPAID',
            'counts' => ['ALL' => 5, 'UNPAID' => 3, 'PAID' => 2],
            'filters' => [],
        ];

        config(['ui.flush_layout.enabled' => true]);
        $masterFlush = view('finance.master-invoices._status_nav', $masterData)->render();
        $this->assertStringContainsString('tw:aria-[current=page]:border-primary tw:aria-[current=page]:font-semibold', $masterFlush);
        $this->assertStringContainsString('ui-tab-strip__count--selected tw:group-aria-[current=page]:font-semibold', $masterFlush);
        $this->assertStringContainsString('ui-tab-strip__count--neutral', $masterFlush);
        $this->assertStringContainsString('tw:bg-warning-container tw:text-on-warning-container', $masterFlush);
        $this->assertStringContainsString('tw:bg-success-container tw:text-on-success-container', $masterFlush);
        $this->assertStringNotContainsString('tw:bg-surface-container-high', $masterFlush);
        $this->assertStringNotContainsString('tw:aria-[current=page]:bg-primary', $masterFlush);
        $this->assertStringNotContainsString('tw:group-aria-[current=page]:bg-primary', $masterFlush);

        config(['ui.flush_layout.enabled' => false]);
        $masterCard = view('finance.master-invoices._status_nav', $masterData)->render();
        $this->assertStringContainsString('tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground', $masterCard);
        $this->assertStringContainsString('tw:group-aria-[current=page]:bg-primary-foreground tw:group-aria-[current=page]:text-primary', $masterCard);
        $this->assertStringNotContainsString('tw:aria-[current=page]:border-primary', $masterCard);

        $po = new PurchaseOrder(['id' => 1, 'po_number' => 'PO/01/2026/001']);
        $po->id = 1;
        $localPo = new LocalPurchaseOrder(['id' => 1, 'po_number' => 'LPO-001']);
        $localPo->id = 1;

        config(['ui.flush_layout.enabled' => true]);
        $poFlush = view('purchasing.po._mmt_satellite_nav', [
            'po' => $po,
            'activeTab' => 'claims',
            'counts' => ['items' => 2, 'shipments' => 1, 'claims' => 1],
        ])->render();
        $this->assertStringContainsString(ServerTabNav::FLUSH_EMBEDDED_NAV, $poFlush);
        $this->assertStringNotContainsString('ui-tab-strip-host', $poFlush);
        $this->assertStringContainsString('tw:bg-error-container tw:text-on-error-container', $poFlush);

        $localFlush = view('finance.local-procurement._mmt_satellite_nav', [
            'purchaseOrder' => $localPo,
            'routePrefix' => 'finance.local-procurement',
            'activeTab' => 'invoices',
            'counts' => ['goods-receipts' => 1, 'invoices' => 2, 'documents' => 0],
        ])->render();
        $this->assertStringContainsString(ServerTabNav::FLUSH_EMBEDDED_NAV, $localFlush);
        $this->assertStringNotContainsString('ui-tab-strip-host', $localFlush);
        $this->assertStringContainsString('tw:aria-[current=page]:border-primary tw:aria-[current=page]:font-semibold', $localFlush);
    }
}
