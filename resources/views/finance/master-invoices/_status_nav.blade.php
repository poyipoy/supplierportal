@php
    $tabs = [
        'ALL' => [
            'label' => __('local_invoice.filters.all_invoices'),
            'icon' => 'layers',
            'tone' => 'tw:bg-surface-container-high tw:text-on-surface-variant',
        ],
        'UNPAID' => [
            'label' => __('finance.drp.unpaid_label'),
            'icon' => 'clock',
            'tone' => 'tw:bg-warning-container tw:text-on-warning-container',
        ],
        'PAID' => [
            'label' => __('finance.drp.paid_label'),
            'icon' => 'badge-check',
            'tone' => 'tw:bg-success-container tw:text-on-success-container',
        ],
    ];

    $activePaymentStatus = strtoupper((string) ($paymentStatus ?? request('payment_status', 'ALL')));
    if (! in_array($activePaymentStatus, ['ALL', 'UNPAID', 'PAID'], true)) {
        $activePaymentStatus = 'ALL';
    }

    $baseQuery = collect($filters ?? request()->except('page'))
        ->except(['page', 'payment_status'])
        ->filter(fn ($value) => $value !== null && $value !== '')
        ->all();

    $cardLinkClass = 'tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:pointer-coarse:min-h-[var(--ui-control-height-md)] tw:grow tw:items-center tw:justify-center tw:gap-2 tw:sm:grow-0 tw:rounded-ui-sm tw:border tw:border-transparent tw:px-3.5 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:bg-surface tw:not-aria-[current=page]:hover:text-on-surface tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground';
@endphp

@foreach($tabs as $key => $tab)
    @php
        $isActive = $activePaymentStatus === $key;
        $queryParams = $key === 'ALL'
            ? $baseQuery
            : array_merge($baseQuery, ['payment_status' => $key]);
        $count = (int) ($counts[$key] ?? 0);
        $countText = isset($regionalFormatter)
            ? $regionalFormatter->money((string) $count, 0)
            : number_format($count);
    @endphp
    <a
        href="{{ route('finance.master-invoices', $queryParams) }}"
        data-server-tab
        data-tab-name="{{ $key }}"
        @if($isActive) aria-current="page" @endif
        class="{{ \App\Support\Ui\ServerTabNav::linkClass($cardLinkClass) }}"
    >
        <x-ui.icon :name="$tab['icon']" size="sm" class="tw:shrink-0" />
        <span>{{ $tab['label'] }}</span>
        <span
            class="{{ \App\Support\Ui\ServerTabNav::countClass('ui-tabular-nums tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:px-1.5 tw:py-0.5 tw:text-ui-xs tw:font-bold tw:leading-none '.$tab['tone'].' tw:group-aria-[current=page]:bg-primary-foreground tw:group-aria-[current=page]:text-primary') }}"
            data-tab-count="{{ $key }}"
        >{{ $countText }}</span>
    </a>
@endforeach

