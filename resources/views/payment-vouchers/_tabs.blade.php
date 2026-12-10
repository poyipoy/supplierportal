{{-- Tab nav contents; rendered for the full page and for every server-tabs fragment so counts stay fresh. --}}
@php
    $activeTab = ($tab ?? 'vouchers') === 'claims' ? 'claims' : 'vouchers';
    $claimsNeedAction = (int) ($actionableClaimsCount ?? 0) > 0;
    $paymentVoucherTabs = [
        'vouchers' => [
            'label' => __('payment_voucher.tabs.vouchers'),
            'icon' => 'receipt',
            'count' => (int) ($voucherCount ?? 0),
            'count_hint' => 'payment_voucher.tabs.count_total',
            'tone' => 'tw:bg-surface tw:text-on-surface-variant',
        ],
        // Finance/admin see claims awaiting their verification, other roles their own claims needing revision;
        // when nothing needs action the badge falls back to the total, as before.
        'claims' => [
            'label' => __('payment_voucher.tabs.employee_claims'),
            'icon' => 'users',
            'count' => $claimsNeedAction ? (int) $actionableClaimsCount : (int) ($totalClaimsCount ?? 0),
            'count_hint' => $claimsNeedAction ? 'payment_voucher.tabs.count_actionable' : 'payment_voucher.tabs.count_total',
            'tone' => $claimsNeedAction
                ? 'tw:bg-warning-container tw:text-warning-container-foreground'
                : 'tw:bg-surface tw:text-on-surface-variant',
        ],
    ];
@endphp
@foreach($paymentVoucherTabs as $key => $tabConfig)
    <a
        href="{{ route($routePrefix.'.index', ['tab' => $key]) }}"
        class="{{ \App\Support\Ui\ServerTabNav::linkClass('tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:pointer-coarse:min-h-[var(--ui-control-height-md)] tw:grow tw:items-center tw:justify-center tw:gap-2 tw:sm:grow-0 tw:rounded-ui-sm tw:px-3.5 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:bg-surface tw:not-aria-[current=page]:hover:text-on-surface tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground') }}"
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
