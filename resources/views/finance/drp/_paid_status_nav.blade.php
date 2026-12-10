{{-- DRP Paid settlement tabs (Finance and read-only Purchasing). Rendered for the full page and every server-tabs fragment so counts and carried filters stay fresh; links + aria-current, not a WAI-ARIA tablist. --}}
@php
    // Built from the validated filters, never the raw query string, so `?q[]=` cannot reach route().
    $carriedQuery = array_filter([
        'q' => $q ?? null,
        'type' => $type ?? null,
        'date_from' => $dateFrom ?? null,
        'date_to' => $dateTo ?? null,
        'overpayment_status' => ($overpaymentStatus ?? null) === 'all' ? null : ($overpaymentStatus ?? null),
    ], static fn ($value): bool => is_string($value) && $value !== '');

    $paidTabs = [
        'unpaid' => ['icon' => 'clock', 'label' => __('finance.drp.unpaid'), 'count' => (int) ($metrics['unpaid_count'] ?? 0)],
        'paid' => ['icon' => 'badge-check', 'label' => __('finance.drp.paid'), 'count' => (int) ($metrics['paid_count'] ?? 0)],
        'all' => ['icon' => 'layers', 'label' => __('finance.drp.all_batches'), 'count' => (int) ($metrics['total_batches'] ?? 0)],
    ];
@endphp
@foreach($paidTabs as $key => $paidTab)
    <a
        href="{{ route($paidRoute, ['tab' => $key, ...$carriedQuery]) }}"
        class="{{ \App\Support\Ui\ServerTabNav::linkClass('tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:pointer-coarse:min-h-[var(--ui-control-height-md)] tw:grow tw:items-center tw:justify-center tw:gap-2 tw:sm:grow-0 tw:rounded-ui-sm tw:border tw:border-transparent tw:px-3.5 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:bg-surface tw:not-aria-[current=page]:hover:text-on-surface tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground') }}"
        data-server-tab
        data-tab-name="{{ $key }}"
        @if(($tab ?? 'unpaid') === $key) aria-current="page" @endif
    >
        <x-ui.icon :name="$paidTab['icon']" size="sm" class="tw:shrink-0" />
        <span>{{ $paidTab['label'] }}</span>
        <span class="{{ \App\Support\Ui\ServerTabNav::countClass('ui-tabular-nums tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:bg-surface tw:px-1.5 tw:py-0.5 tw:text-ui-xs tw:font-bold tw:leading-none tw:text-on-surface-variant tw:group-aria-[current=page]:bg-primary-foreground tw:group-aria-[current=page]:text-primary') }}" data-tab-count="{{ $key }}">{{ $paidTab['count'] }}</span>
    </a>
@endforeach
