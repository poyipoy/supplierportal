{{-- Queue tab nav; rendered for the full page and every server-tabs fragment so carried filters and counts stay fresh. --}}
@php
    use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters as Queues;

    // The overdue switch only narrows the settlement-needed queue, so it is not carried across tabs.
    $carriedQuery = array_filter([
        'q' => filled($filters['q'] ?? null) ? trim((string) $filters['q']) : null,
        'department' => $selectedDepartment?->hash,
        'category' => $filters['category'] ?? null,
        'disbursed_from' => $filters['disbursed_from'] ?? null,
        'disbursed_to' => $filters['disbursed_to'] ?? null,
    ], static fn ($value): bool => $value !== null && $value !== '');

    $queueIcons = [
        Queues::QUEUE_NEEDS_SETTLEMENT => 'file-text',
        Queues::QUEUE_AWAITING_FINANCE => 'clock',
        Queues::QUEUE_AWAITING_SHORTFALL_PAYMENT => 'wallet',
        Queues::QUEUE_NOT_DISBURSED => 'hourglass',
        Queues::QUEUE_SETTLED => 'badge-check',
        Queues::QUEUE_ALL => 'list',
    ];
@endphp
@foreach($queueIcons as $key => $icon)
    @php
        $count = (int) ($queueCounts[$key] ?? 0);
        $countText = $regionalFormatter->money((string) $count, 0);
        $pillTone = $key === Queues::QUEUE_NEEDS_SETTLEMENT && $count > 0
            ? 'tw:bg-warning-container tw:text-warning-container-foreground'
            : 'tw:bg-surface tw:text-on-surface-variant';
    @endphp
    <a
        href="{{ route('finance.ga-claims.advances.index', ['queue' => $key, ...$carriedQuery]) }}"
        class="{{ \App\Support\Ui\ServerTabNav::linkClass('tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:pointer-coarse:min-h-[var(--ui-control-height-md)] tw:grow tw:items-center tw:justify-center tw:gap-2 tw:sm:grow-0 tw:rounded-ui-sm tw:border tw:border-transparent tw:px-3.5 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:bg-surface tw:not-aria-[current=page]:hover:text-on-surface tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground') }}"
        data-server-tab
        data-tab-name="{{ $key }}"
        @if($queue === $key) aria-current="page" @endif
    >
        <x-ui.icon :name="$icon" size="sm" class="tw:shrink-0" />
        <span>{{ __('ga.monitoring.queues.'.$key) }}</span>
        <span class="{{ \App\Support\Ui\ServerTabNav::countClass('ui-tabular-nums tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:px-1.5 tw:py-0.5 tw:text-ui-xs tw:font-bold tw:leading-none '.($pillTone).' tw:group-aria-[current=page]:bg-primary-foreground tw:group-aria-[current=page]:text-primary') }}">
            <span aria-hidden="true">{{ $countText }}</span>
            <span class="tw:sr-only">{{ __('ga.monitoring.tabs.count_hint', ['count' => $countText]) }}</span>
        </span>
    </a>
@endforeach
