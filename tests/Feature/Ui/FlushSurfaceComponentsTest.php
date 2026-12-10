<?php

namespace Tests\Feature\Ui;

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
                'blade' => '<x-ui.tab-list label="Tabs" active="a" :tabs="[[\'id\' => \'a\', \'label\' => \'A\'], [\'id\' => \'b\', \'label\' => \'B\']]" />',
                'flush_has' => ['ui-tab-strip', 'ui-flush-edge'],
                'flush_lacks' => ['tw:bg-surface-container'],
                'card_has' => ['tw:bg-surface-container'],
                'card_lacks' => ['ui-tab-strip'],
            ],
            'server_tab_nav' => [
                'blade' => '<x-ui.server-tab-nav label="Queue"><a href="#a" aria-current="page">All</a></x-ui.server-tab-nav>',
                'flush_has' => ['ui-server-tab-nav', 'ui-flush-edge'],
                'flush_lacks' => ['tw:bg-surface-container'],
                'card_has' => ['tw:bg-surface-container'],
                'card_lacks' => ['ui-server-tab-nav'],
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
}
