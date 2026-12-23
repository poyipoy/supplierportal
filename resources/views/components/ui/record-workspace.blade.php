@props([
    'id',
    'storageKey' => null,
    'defaultRatio' => 40,
    'minRatio' => 0,
    'maxRatio' => 100,
    'variant' => 'split',
    'topTabs' => null,
    'topActive' => null,
    'topTabsLabel' => null,
    'bottomTabs' => null,
    'bottomActive' => null,
    'bottomTabsLabel' => null,
])

{{--
    Infor LN record workspace (detail pages): the session band (header slot), a top pane with the
    record's own fields (optionally tabbed), a horizontal splitter, and a bottom pane of satellite
    tabs (lines, documents, history), each holding one grid or list. Flush surface only gets the
    fixed-height split; the card branch stacks the same content. Panes are <x-ui.record-pane>.
    Tabs: arrays for <x-ui.tab-list> ([id, label, icon?, count?, tone?]); each id names its pane.
--}}
@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $isSplit = $variant !== 'single' && isset($bottom) && trim((string) $bottom) !== '';
    $resolvedKey = is_string($storageKey) && trim($storageKey) !== '' ? trim($storageKey) : $id;
    $topId = $id.'-top';
    $bottomId = $id.'-bottom';
    $hasTopTabs = is_array($topTabs) && count($topTabs) > 0;
    $hasBottomTabs = is_array($bottomTabs) && count($bottomTabs) > 0;
    $rootClass = $isFlush ? 'ui-record-ws ui-flush-edge' : 'ui-record-ws tw:flex tw:flex-col tw:gap-5';
    $paneHostClass = $isFlush ? '' : 'tw:flex tw:flex-col tw:gap-4';
@endphp

<section
    {{ $attributes->class([$rootClass]) }}
    id="{{ $id }}"
    data-record-workspace
    data-record-key="{{ $resolvedKey }}"
    data-record-variant="{{ $isSplit ? 'split' : 'single' }}"
    data-default-ratio="{{ (int) $defaultRatio }}"
    data-min-ratio="{{ (int) $minRatio }}"
    data-max-ratio="{{ (int) $maxRatio }}"
    data-resized-template="{{ __('common.record_workspace.resized', ['ratio' => '__RATIO__']) }}"
>
    @isset($header)
        {{ $header }}
    @endisset

    @if($isFlush && $isSplit)
        {{-- Pre-paint fit: the lazy record-workspace module sets the fill height and the saved top ratio only
             after it loads, so every Prev/Next reload first painted a stacked, full-height top pane that then
             jumped to the saved split. This applies the same two values before first paint; the module still
             owns resizing, keyboard and persistence and refines the height afterwards. Keep the thresholds and
             the storage key in step with record-workspace.js (MIN_FILL_*, 320) and splitter.js (PANE_STORAGE_PREFIX,
             clampPaneRatio); tests/js/record-workspace-prepaint.test.mjs locks them. --}}
        <script>
            (() => {
                const root = document.currentScript && document.currentScript.parentElement;
                if (!root || document.documentElement.dataset.surface !== 'flush') return;
                if (window.innerWidth < 768 || window.innerHeight < 480) return;
                const height = Math.floor(window.innerHeight - Math.max(0, root.getBoundingClientRect().top + (window.scrollY || 0)));
                if (height < 320) return;
                const bound = (raw, fallback) => (raw !== undefined && raw !== '' && Number.isFinite(Number(raw)) && Number(raw) >= 0 ? Number(raw) : fallback);
                const min = bound(root.dataset.minRatio, 0);
                const max = bound(root.dataset.maxRatio, 100);
                const fallback = Math.min(max, Math.max(min, Math.round(bound(root.dataset.defaultRatio, 40))));
                let ratio = fallback;
                try {
                    const raw = window.localStorage.getItem('adasi.pane.record.' + (root.dataset.recordKey || root.id || 'record') + '.ratio');
                    if (raw !== null && raw !== '' && Number.isFinite(Number(raw))) {
                        const clamped = Math.min(max, Math.max(min, Math.round(Number(raw))));
                        if (clamped > 0 && clamped < 100) ratio = clamped;
                    }
                } catch (e) {}
                root.style.setProperty('--ui-record-ws-height', height + 'px');
                root.style.setProperty('--ui-record-top-ratio', String(ratio));
                root.dataset.recordFill = 'true';
            })();
        </script>
    @endif

    <div @class(['ui-record-ws__body' => $isFlush, 'tw:flex tw:flex-col tw:gap-5' => ! $isFlush]) data-record-body>
        <div
            id="{{ $topId }}"
            @class(['ui-record-ws__top' => $isFlush, $paneHostClass => ! $isFlush])
            data-record-top
            role="region"
            aria-label="{{ __('common.record_workspace.header_region') }}"
        >
            @if($hasTopTabs)
                <x-ui.tab-list
                    class="ui-record-ws__tabs"
                    :label="$topTabsLabel ?? __('common.record_workspace.header_tabs')"
                    :tabs="$topTabs"
                    :active="$topActive"
                />
            @endif
            <div @class(['ui-record-ws__panes ui-record-ws__panes--top' => $isFlush])>
                {{ $slot }}
            </div>
        </div>

        @if($isSplit)
            @if($isFlush)
                <x-ui.splitter
                    orientation="horizontal"
                    class="ui-record-ws__splitter"
                    data-record-splitter
                    :controls="$topId"
                    :label="__('common.record_workspace.resize')"
                    :min="(int) $minRatio"
                    :max="(int) $maxRatio"
                    :value="(int) $defaultRatio"
                    :valuetext="(int) $defaultRatio.'%'"
                />
            @endif

            <div
                id="{{ $bottomId }}"
                @class(['ui-record-ws__bottom' => $isFlush, $paneHostClass => ! $isFlush])
                data-record-bottom
                role="region"
                aria-label="{{ __('common.record_workspace.related_region') }}"
            >
                @if($hasBottomTabs)
                    <x-ui.tab-list
                        class="ui-record-ws__tabs"
                        :label="$bottomTabsLabel ?? __('common.record_workspace.related_tabs')"
                        :tabs="$bottomTabs"
                        :active="$bottomActive"
                    />
                @endif
                <div @class(['ui-record-ws__panes ui-record-ws__panes--bottom' => $isFlush])>
                    {{ $bottom }}
                </div>
            </div>
        @endif
    </div>

    <p class="tw:sr-only" aria-live="polite" data-record-live></p>
</section>
