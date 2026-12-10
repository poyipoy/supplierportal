{{-- Tab nav contents; rendered for the full page and every server-tabs fragment so carried filters and counts stay fresh. --}}
@php
    $activeTab = ($tab ?? 'pending') === 'history' ? 'history' : 'pending';
    $carriedQuery = array_filter([
        'q' => filled($filters['q'] ?? null) ? trim((string) $filters['q']) : null,
        'department' => $selectedDepartment?->hash,
        'category' => filled($filters['category'] ?? null) ? (string) $filters['category'] : null,
    ], static fn ($value): bool => $value !== null && $value !== '');

    $pendingTotal = (int) ($pendingCount ?? 0);
    $historyTotal = (int) ($historyCount ?? 0);

    $approvalTabs = [
        'pending' => [
            'label' => __('ga.dept_head.tabs.pending'),
            'icon' => 'clock',
            'count' => $pendingTotal,
            'count_hint' => 'ga.dept_head.tabs.count_pending',
            'tone' => $pendingTotal > 0
                ? 'tw:bg-warning-container tw:text-warning-container-foreground'
                : 'tw:bg-surface tw:text-on-surface-variant',
        ],
        'history' => [
            'label' => __('ga.dept_head.tabs.history'),
            'icon' => 'history',
            'count' => $historyTotal,
            'count_hint' => 'ga.dept_head.tabs.count_history',
            'tone' => 'tw:bg-surface tw:text-on-surface-variant',
        ],
    ];
@endphp
@foreach($approvalTabs as $key => $tabConfig)
    <a
        href="{{ route('dept-head.approvals.index', ['tab' => $key, ...$carriedQuery]) }}"
        class="{{ \App\Support\Ui\ServerTabNav::linkClass('tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:pointer-coarse:min-h-[var(--ui-control-height-md)] tw:grow tw:items-center tw:justify-center tw:gap-2 tw:sm:grow-0 tw:rounded-ui-sm tw:border tw:border-transparent tw:px-3.5 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:bg-surface tw:not-aria-[current=page]:hover:text-on-surface tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground') }}"
        data-server-tab
        data-tab-name="{{ $key }}"
        @if($activeTab === $key) aria-current="page" @endif
    >
        <x-ui.icon :name="$tabConfig['icon']" size="sm" class="tw:shrink-0" />
        <span>{{ $tabConfig['label'] }}</span>
        <span class="{{ \App\Support\Ui\ServerTabNav::countClass('ui-tabular-nums tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:px-1.5 tw:py-0.5 tw:text-ui-xs tw:font-bold tw:leading-none '.($tabConfig['tone']).' tw:group-aria-[current=page]:bg-primary-foreground tw:group-aria-[current=page]:text-primary') }}">
            <span aria-hidden="true">{{ number_format($tabConfig['count']) }}</span>
            <span class="tw:sr-only">{{ __($tabConfig['count_hint'], ['count' => number_format($tabConfig['count'])]) }}</span>
        </span>
    </a>
@endforeach
