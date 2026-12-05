@extends('layouts.app')
@section('title', __('ga.self_service.page_title'))
@section('page-title', __('navigation.claim_vouchers'))

@section('content')
@php
    use App\Enums\GaClaimStatus;
    use App\Models\GaClaim;
    use App\Support\StatusHelper;

    $resetUrl = route($routePrefix.'.index');
    $hasFilters = ! empty($filters['status']) || ! empty($filters['claim_type']);
@endphp

<div class="tw:grid tw:gap-6 tw:pb-12">
    <x-ui.page-header
        :title="__('ga.self_service.heading')"
        :description="__('ga.self_service.description')"
        :eyebrow="__('navigation.claim_vouchers')"
    >
        <x-slot:actions>
            @if($employee && $employee->is_active)
                <x-ui.button :href="route($routePrefix.'.create')" variant="primary" size="md">
                    <x-slot:leading><x-ui.icon name="plus" size="sm" /></x-slot:leading>
                    {{ __('navigation.submit_claim_voucher') }}
                </x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    @if(! $employee)
        <x-ui.alert tone="warning" :title="__('ga.self_service.unlinked_title')">
            {{ __('ga.self_service.unlinked_body') }}
        </x-ui.alert>
    @elseif(! $employee->is_active)
        <x-ui.alert tone="error" :title="__('ga.self_service.inactive_title')">
            {{ __('ga.self_service.inactive_body') }}
        </x-ui.alert>
    @else
        {{-- Read-only Employee & Destination Bank Summary --}}
        <x-ui.card>
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-4 tw:text-ui-xs">
                <div class="tw:grid tw:gap-0.5">
                    <span class="tw:font-semibold tw:text-on-surface-variant">{{ __('ga.self_service.account_owner') }}</span>
                    <span class="tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ $employee->name }} · {{ $employee->department }}</span>
                </div>
                @php
                    $activeEmployeeBanks = $employee->activeBankAccounts ?? collect();
                    $primaryEmployeeBank = $activeEmployeeBanks->firstWhere('is_primary', true) ?? $activeEmployeeBanks->first();
                @endphp
                <div class="tw:grid tw:gap-0.5">
                    <span class="tw:font-semibold tw:text-on-surface-variant">{{ __('ga.labels.bank_account') }} ({{ __('payment_voucher.methods.bank') }})</span>
                    <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ $primaryEmployeeBank?->bank_name ?? $employee->bank_name }} · <span class="ui-tabular-nums">{{ $primaryEmployeeBank?->account_number ?? $employee->account_number }}</span> ({{ $primaryEmployeeBank?->account_holder_name ?? $employee->account_holder_name }})
                        @if($activeEmployeeBanks->count() > 1)
                            <span class="tw:ms-1 tw:inline-flex tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-info/10 tw:text-info">
                                {{ __('ga.bank_accounts.more_active_inline', ['count' => $activeEmployeeBanks->count() - 1]) }}
                            </span>
                        @endif
                    </span>
                </div>
            </div>
        </x-ui.card>
    @endif

    <x-ui.filter-bar
        id="selfServiceClaimsFilter"
        :action="$resetUrl"
        :aria-label="__('ga.self_service.heading')"
        :has-active-filters="$hasFilters"
        :reset-url="$resetUrl"
        :reset-label="__('common.actions.reset')"
        :submit-label="__('payment_voucher.actions.apply_filters')"
    >
        <x-slot:filters>
            <label for="ss-claim-status" class="tw:sr-only">{{ __('local_invoice.labels.status') }}</label>
            <select id="ss-claim-status" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-48">
                <option value="">{{ __('payment_voucher.filters.all_statuses') }}</option>
                @foreach(GaClaimStatus::cases() as $st)
                    <option value="{{ $st->value }}" @selected(($filters['status'] ?? '') === $st->value)>
                        {{ $st->label() }}
                    </option>
                @endforeach
            </select>

            <label for="ss-claim-type" class="tw:sr-only">{{ __('ga.labels.claim_type') }}</label>
            <select id="ss-claim-type" name="claim_type" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-48">
                <option value="">{{ __('ga.filters.all_claim_types') }}</option>
                @foreach($claimTypes as $type)
                    <option value="{{ $type }}" @selected(($filters['claim_type'] ?? '') === $type)>
                        {{ GaClaim::claimTypeLabel($type) }}
                    </option>
                @endforeach
            </select>
        </x-slot:filters>
    </x-ui.filter-bar>

    @if(isset($drafts) && $drafts->isNotEmpty())
        <x-ui.card :title="__('ga.drafts.title')" padding="sm">
            <ul class="tw:m-0 tw:p-0 tw:list-none tw:grid tw:gap-2 tw:text-ui-xs">
                @foreach($drafts as $draftItem)
                    <li class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:py-1.5 tw:border-b tw:border-outline-variant">
                        <span class="tw:text-on-surface">
                            <strong>{{ $draftItem->summary ?: __('ga.drafts.untitled') }}</strong>
                            <span class="tw:text-on-surface-variant"> · {{ __('ga.drafts.last_updated') }} {{ $regionalFormatter->timestamp($draftItem->updated_at) }}</span>
                        </span>
                        <x-ui.button :href="route($routePrefix.'.drafts.edit', $draftItem)" variant="outline" size="sm">{{ __('ga.drafts.continue') }}</x-ui.button>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif

    <x-ui.data-table
        :title="__('ga.self_service.table_title')"
        :description="__('ga.list.summary', ['count' => $claims->total()])"
        :empty="$claims->isEmpty()"
    >
        <x-slot:emptyState>
            <x-ui.empty-state
                icon="receipt"
                :title="__('ga.self_service.empty')"
                :actionUrl="($employee && $employee->is_active) ? route($routePrefix.'.create') : null"
                :actionText="($employee && $employee->is_active) ? __('navigation.submit_claim_voucher') : null"
            />
        </x-slot:emptyState>

        <x-slot:cards>
            @foreach($claims as $claim)
                <article class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-2.5">
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                        <div class="tw:min-w-0">
                            <a href="{{ route($routePrefix.'.show', $claim) }}" class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-primary tw:no-underline tw:hover:underline">
                                {{ $claim->claim_number }}
                            </a>
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">
                                {{ $claim->typeDisplay() }} · {{ $regionalFormatter->date($claim->claim_date, 'human') ?? '-' }}
                            </p>
                            @include('ga.claims.partials.advance-state-note', ['claim' => $claim, 'align' => 'start'])
                        </div>
                        <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)">
                            {{ StatusHelper::gaClaimLabel($claim->status) }}
                        </x-ui.status-chip>
                    </div>

                    @if($claim->description)
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant tw:truncate">{{ $claim->description }}</p>
                    @endif

                    <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2.5">
                        <span class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-on-surface">
                            Rp {{ $regionalFormatter->money($claim->amount, 2) }}
                        </span>
                        <div class="tw:flex tw:items-center tw:gap-1.5">
                            @if($claim->paymentVoucher)
                                <x-ui.row-action
                                    :href="route($routePrefix.'.voucher.print', $claim)"
                                    target="_blank"
                                    rel="noopener"
                                    tone="neutral"
                                    icon="printer"
                                    :label="__('payment_voucher.actions.print_pdf')"
                                    :context="$claim->paymentVoucher->voucher_number"
                                />
                            @endif
                            <x-ui.row-action
                                :href="route($routePrefix.'.show', $claim)"
                                :context="$claim->claim_number"
                            />
                        </div>
                    </div>
                </article>
            @endforeach
        </x-slot:cards>

        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
            <thead>
                <tr>
                    <th scope="col">{{ __('ga.detail.number') }}</th>
                    <th scope="col">{{ __('ga.labels.claim_type') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.date') }}</th>
                    <th scope="col">{{ __('payment_voucher.labels.voucher_number') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('ga.labels.claim_amount') }}</th>
                    <th scope="col" class="tw:text-center">{{ __('local_invoice.labels.status') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($claims as $claim)
                    <tr>
                        <td>
                            <a href="{{ route($routePrefix.'.show', $claim) }}" class="ui-tabular-nums tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline">
                                {{ $claim->claim_number }}
                            </a>
                            @if($claim->description)
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:max-w-xs tw:truncate">{{ $claim->description }}</div>
                            @endif
                        </td>
                        <td>
                            <span class="tw:inline-flex tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary">
                                {{ $claim->typeDisplay() }}
                            </span>
                        </td>
                        <td>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ $regionalFormatter->date($claim->claim_date, 'human') ?? '-' }}</span>
                        </td>
                        <td>
                            @if($claim->paymentVoucher)
                                <span class="ui-tabular-nums tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ $claim->paymentVoucher->voucher_number }}</span>
                            @else
                                <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                            @endif
                        </td>
                        <td class="tw:text-end ui-tabular-nums tw:font-bold tw:text-on-surface">
                            Rp {{ $regionalFormatter->money($claim->amount, 2) }}
                        </td>
                        <td class="tw:text-center">
                            <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)">
                                {{ StatusHelper::gaClaimLabel($claim->status) }}
                            </x-ui.status-chip>
                            @include('ga.claims.partials.advance-state-note', ['claim' => $claim])
                        </td>
                        <td class="tw:text-end">
                            <div class="tw:inline-flex tw:items-center tw:justify-end tw:gap-1.5">
                                @if($claim->paymentVoucher)
                                    <x-ui.row-action
                                        :href="route($routePrefix.'.voucher.print', $claim)"
                                        target="_blank"
                                        rel="noopener"
                                        tone="neutral"
                                        icon="printer"
                                        :label="__('payment_voucher.actions.print_pdf')"
                                        :context="$claim->paymentVoucher->voucher_number"
                                    />
                                @endif
                                <x-ui.row-action
                                    :href="route($routePrefix.'.show', $claim)"
                                    :context="$claim->claim_number"
                                />
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if($claims->hasPages())
            <x-slot:pagination>
                {{ $claims->links() }}
            </x-slot:pagination>
        @endif
    </x-ui.data-table>
</div>
@endsection
