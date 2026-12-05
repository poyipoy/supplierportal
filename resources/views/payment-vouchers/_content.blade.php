{{-- Swapped by server tabs: per-tab filters, table, pagination and empty state. --}}
@php
    use App\Enums\GaClaimStatus;
    use App\Models\GaClaim;
    use App\Models\PaymentVoucher;
    use App\Support\StatusHelper;

    $activeTab = ($tab ?? 'vouchers') === 'claims' ? 'claims' : 'vouchers';
@endphp

@if($activeTab === 'claims')
    @if($canExportNominative ?? $isFinanceOrAdmin)
        <x-ui.card :title="__('ga.nominative_export.title')" padding="sm">
            <form method="POST" action="{{ $nominativeExportUrl ?? route('finance.ga-claims.nominative-export') }}" class="tw:flex tw:flex-wrap tw:items-end tw:gap-3">
                @csrf
                <x-ui.date-range-picker start-name="date_from" end-name="date_to" :start-value="old('date_from')" :end-value="old('date_to')" />
                <x-ui.button type="submit" variant="outline" size="sm">
                    <x-slot:leading><x-ui.icon name="download" size="sm" /></x-slot:leading>
                    {{ __('ga.nominative_export.submit') }}
                </x-ui.button>
            </form>
            @if($errors->nominativeExport->any())
                <p class="ui-field-error tw:mt-2" role="alert">{{ $errors->nominativeExport->first() }}</p>
            @endif
            <p class="tw:m-0 tw:mt-2 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.nominative_export.help') }}</p>
        </x-ui.card>
    @endif
    @php
        $claimsResetUrl = route($routePrefix.'.index', ['tab' => 'claims']);
        $claimsBuildRemoveUrl = static function (array $dropKeys) use ($routePrefix): string {
            $query = request()->query();
            $query['tab'] = 'claims';
            foreach ($dropKeys as $key) {
                unset($query[$key]);
            }

            return route($routePrefix.'.index', $query);
        };

        $claimsAdvancedCount = collect([
            ! empty($filters['date_from']) || ! empty($filters['date_to']),
        ])->filter()->count();

        $claimsActiveChips = [];
        if (! empty($filters['q'])) {
            $claimsActiveChips[] = [
                'key' => 'q',
                'label' => __('payment_voucher.filters.search'),
                'value' => (string) $filters['q'],
                'removeUrl' => $claimsBuildRemoveUrl(['q']),
            ];
        }
        if (! empty($filters['status'])) {
            $claimsActiveChips[] = [
                'key' => 'status',
                'label' => __('payment_voucher.filters.status'),
                'value' => StatusHelper::gaClaimLabel((string) $filters['status']),
                'removeUrl' => $claimsBuildRemoveUrl(['status']),
            ];
        }
        if (! empty($filters['claim_type'])) {
            $claimsActiveChips[] = [
                'key' => 'claim_type',
                'label' => __('ga.labels.claim_type'),
                'value' => GaClaim::claimTypeLabel((string) $filters['claim_type']),
                'removeUrl' => $claimsBuildRemoveUrl(['claim_type']),
            ];
        }
        if (! empty($selectedClaimDepartment)) {
            $claimsActiveChips[] = [
                'key' => 'department',
                'label' => __('departments.filters.department_label'),
                'value' => $selectedClaimDepartment->name,
                'removeUrl' => $claimsBuildRemoveUrl(['department']),
            ];
        }
        if (! empty($filters['date_from']) || ! empty($filters['date_to'])) {
            $claimDateValue = ! empty($filters['date_from']) && ! empty($filters['date_to'])
                ? $filters['date_from'].' - '.$filters['date_to']
                : (string) ($filters['date_from'] ?: $filters['date_to']);
            $claimsActiveChips[] = [
                'key' => 'date_range',
                'label' => __('payment_voucher.filters.date_range'),
                'value' => $claimDateValue,
                'removeUrl' => $claimsBuildRemoveUrl(['date_from', 'date_to']),
            ];
        }
    @endphp

    <x-ui.data-table
        :title="__('payment_voucher.tabs.employee_claims')"
        :description="__('ga.list.summary', ['count' => $claims->total()])"
        :empty="$claims->isEmpty()"
        :scrollLabel="__('payment_voucher.table.scroll_label')"
    >
        <x-slot:filters>
            <x-ui.filter-bar
                id="pvClaimsFilterForm"
                :action="route($routePrefix.'.index')"
                :aria-label="__('payment_voucher.tabs.employee_claims')"
                variant="embedded"
                :server-tabs="true"
                advanced-id="pvClaimsMoreFilters"
                :advanced-count="$claimsAdvancedCount"
                :advanced-open="$claimsAdvancedCount > 0"
                :has-active-filters="count($claimsActiveChips) > 0"
                :reset-url="$claimsResetUrl"
                :reset-label="__('payment_voucher.actions.reset_filters')"
                :submit-label="__('payment_voucher.actions.apply_filters')"
            >
                <x-slot:hidden>
                    <input type="hidden" name="tab" value="claims">
                </x-slot:hidden>

                <x-slot:search>
                    <label for="pv-claims-q" class="tw:sr-only">{{ __('payment_voucher.filters.search') }}</label>
                    <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                    <input
                        id="pv-claims-q"
                        type="search"
                        name="q"
                        value="{{ $filters['q'] ?? '' }}"
                        placeholder="{{ __('ga.filters.claim_search_placeholder') }}"
                        maxlength="120"
                        autocomplete="off"
                        class="ui-input ui-input--sm ui-filter-bar__search-input"
                    >
                </x-slot:search>

                <x-slot:filters>
                    <label for="pv-claims-status" class="tw:sr-only">{{ __('payment_voucher.filters.status') }}</label>
                    <select
                        id="pv-claims-status"
                        name="status"
                        class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[170px]"
                    >
                        <option value="">{{ __('payment_voucher.filters.all_statuses') }}</option>
                        @foreach(GaClaimStatus::cases() as $claimStatus)
                            <option value="{{ $claimStatus->value }}" @selected(($filters['status'] ?? '') === $claimStatus->value)>
                                {{ $claimStatus->label() }}
                            </option>
                        @endforeach
                    </select>

                    <label for="pv-claims-type" class="tw:sr-only">{{ __('ga.labels.claim_type') }}</label>
                    <select
                        id="pv-claims-type"
                        name="claim_type"
                        class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[170px]"
                    >
                        <option value="">{{ __('ga.filters.all_claim_types') }}</option>
                        @foreach($claimTypes as $typeOption)
                            <option value="{{ $typeOption }}" @selected(($filters['claim_type'] ?? '') === $typeOption)>
                                {{ GaClaim::claimTypeLabel($typeOption) }}
                            </option>
                        @endforeach
                    </select>

                    <label for="pv-claims-department" class="tw:sr-only">{{ __('departments.filters.department_label') }}</label>
                    <select
                        id="pv-claims-department"
                        name="department"
                        class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[180px]"
                    >
                        <option value="">{{ __('departments.filters.all_departments') }}</option>
                        @foreach(($filterDepartments ?? collect()) as $deptOption)
                            <option value="{{ $deptOption->hash }}" @selected(($selectedClaimDepartment?->id ?? null) === $deptOption->id)>
                                {{ $deptOption->name }}@if(! $deptOption->is_active) ({{ __('departments.status.inactive') }})@endif
                            </option>
                        @endforeach
                    </select>
                </x-slot:filters>

                <x-slot:advanced>
                    <div>
                        <span class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">
                            {{ __('payment_voucher.filters.date_range') }}
                        </span>
                        <x-ui.date-range-picker
                            id="pv-claims-date-range"
                            startName="date_from"
                            endName="date_to"
                            :startValue="$filters['date_from'] ?? null"
                            :endValue="$filters['date_to'] ?? null"
                            compact
                            class="tw:w-full"
                        />
                    </div>
                </x-slot:advanced>

                <x-slot:chips>
                    <x-ui.filter-chips :items="$claimsActiveChips" :clear-url="$claimsResetUrl" :server-tabs="true" />
                </x-slot:chips>
            </x-ui.filter-bar>
        </x-slot:filters>

        <x-slot:emptyState>
            <x-ui.empty-state
                icon="users"
                :title="__('ga.list.empty')"
                :actionUrl="route($routePrefix.'.create', ['payee_type' => PaymentVoucher::PAYEE_EMPLOYEE])"
                :actionText="__('payment_voucher.actions.new_employee_claim')"
            />
        </x-slot:emptyState>

        <x-slot:cards>
            @foreach($claims as $claimItem)
                @php
                    $claimDetailUrl = $isFinanceOrAdmin
                        ? route('finance.ga-claims.show', $claimItem)
                        : route($routePrefix.'.claims.show', $claimItem);
                @endphp
                <article class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-2.5">
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                        <div class="tw:min-w-0">
                            <a href="{{ $claimDetailUrl }}" class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-primary tw:no-underline tw:hover:underline">
                                {{ $claimItem->claim_number }}
                            </a>
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">
                                {{ $claimItem->typeDisplay() }} · {{ $regionalFormatter->date($claimItem->claim_date, 'human') ?? '-' }}
                            </p>
                            @include('ga.claims.partials.advance-state-note', ['claim' => $claimItem, 'align' => 'start'])
                        </div>
                        <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claimItem->status)">
                            {{ StatusHelper::gaClaimLabel($claimItem->status) }}
                        </x-ui.status-chip>
                    </div>

                    <div class="tw:min-w-0">
                        <div class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $claimItem->employee?->name }}</div>
                        <div class="tw:text-ui-xs tw:text-on-surface-variant">
                            {{ $claimItem->resolvedDepartmentName() }}
                            @if($claimItem->paymentVoucher)
                                · {{ __('payment_voucher.labels.voucher_number') }}: <span class="ui-tabular-nums tw:font-semibold">{{ $claimItem->paymentVoucher->voucher_number }}</span>
                            @endif
                        </div>
                    </div>

                    <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2.5">
                        <span class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-on-surface">
                            Rp {{ $regionalFormatter->money($claimItem->amount, 2) }}
                        </span>
                        <x-ui.row-action
                            :href="$claimDetailUrl"
                            :context="$claimItem->claim_number"
                        />
                    </div>
                </article>
            @endforeach
        </x-slot:cards>

        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
            <thead>
                <tr>
                    <th scope="col">{{ __('ga.detail.number') }}</th>
                    <th scope="col">{{ __('ga.labels.employee_payee') }}</th>
                    <th scope="col">{{ __('ga.labels.claim_type') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.date') }}</th>
                    <th scope="col">{{ __('payment_voucher.labels.voucher_number') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('ga.labels.claim_amount') }}</th>
                    <th scope="col" class="tw:text-center">{{ __('local_invoice.labels.status') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($claims as $claimItem)
                    @php
                        $claimDetailUrl = $isFinanceOrAdmin
                            ? route('finance.ga-claims.show', $claimItem)
                            : route($routePrefix.'.claims.show', $claimItem);
                        $claimVoucherPrintUrl = $isFinanceOrAdmin
                            ? route('finance.ga-claims.voucher.print', $claimItem)
                            : route($routePrefix.'.claims.voucher.print', $claimItem);
                    @endphp
                    <tr>
                        <td>
                            <a href="{{ $claimDetailUrl }}" class="ui-tabular-nums tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline">
                                {{ $claimItem->claim_number }}
                            </a>
                        </td>
                        <td>
                            <div class="tw:font-semibold tw:text-on-surface">{{ $claimItem->employee?->name }}</div>
                            <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $claimItem->resolvedDepartmentName() }}</div>
                        </td>
                        <td>
                            <span class="tw:inline-flex tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary">
                                {{ $claimItem->typeDisplay() }}
                            </span>
                        </td>
                        <td>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant">
                                {{ $regionalFormatter->date($claimItem->claim_date, 'human') ?? '-' }}
                            </span>
                        </td>
                        <td>
                            @if($claimItem->paymentVoucher)
                                <a href="{{ route($routePrefix.'.show', $claimItem->paymentVoucher) }}" class="ui-tabular-nums tw:text-ui-xs tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline">
                                    {{ $claimItem->paymentVoucher->voucher_number }}
                                </a>
                            @else
                                <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                            @endif
                        </td>
                        <td class="tw:text-end ui-tabular-nums tw:font-bold tw:text-on-surface">
                            Rp {{ $regionalFormatter->money($claimItem->amount, 2) }}
                        </td>
                        <td class="tw:text-center">
                            <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claimItem->status)">
                                {{ StatusHelper::gaClaimLabel($claimItem->status) }}
                            </x-ui.status-chip>
                            @include('ga.claims.partials.advance-state-note', ['claim' => $claimItem])
                        </td>
                        <td class="tw:text-end">
                            <div class="tw:inline-flex tw:items-center tw:justify-end tw:gap-1.5">
                                @if($claimItem->paymentVoucher)
                                    <x-ui.row-action
                                        :href="$claimVoucherPrintUrl"
                                        target="_blank"
                                        rel="noopener"
                                        tone="neutral"
                                        icon="printer"
                                        :label="__('payment_voucher.actions.print_pdf')"
                                        :context="$claimItem->paymentVoucher->voucher_number"
                                    />
                                @endif
                                <x-ui.row-action
                                    :href="$claimDetailUrl"
                                    :context="$claimItem->claim_number"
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
@else
    @php
        $pvResetUrl = route($routePrefix.'.index');
        $pvBuildRemoveUrl = static function (array $dropKeys) use ($pvResetUrl): string {
            $query = request()->query();
            foreach ($dropKeys as $key) {
                unset($query[$key]);
            }

            return $query === [] ? $pvResetUrl : $pvResetUrl.'?'.http_build_query($query);
        };

        $pvAdvancedCount = collect([
            ! empty($filters['payee_type']),
            ! empty($selectedPayeeDepartment),
            ! empty($filters['date_from']) || ! empty($filters['date_to']),
        ])->filter()->count();

        $pvActiveChips = [];
        if (! empty($filters['q'])) {
            $pvActiveChips[] = [
                'key' => 'q',
                'label' => __('payment_voucher.filters.search'),
                'value' => (string) $filters['q'],
                'removeUrl' => $pvBuildRemoveUrl(['q']),
            ];
        }
        if (! empty($filters['status'])) {
            $pvActiveChips[] = [
                'key' => 'status',
                'label' => __('payment_voucher.filters.status'),
                'value' => StatusHelper::localFinanceLabel((string) $filters['status']),
                'removeUrl' => $pvBuildRemoveUrl(['status']),
            ];
        }
        if (! empty($filters['department'])) {
            $pvActiveChips[] = [
                'key' => 'department',
                'label' => __('payment_voucher.filters.department'),
                'value' => PaymentVoucher::departmentLabel((string) $filters['department']),
                'removeUrl' => $pvBuildRemoveUrl(['department']),
            ];
        }
        if (! empty($filters['payee_type'])) {
            $pvActiveChips[] = [
                'key' => 'payee_type',
                'label' => __('payment_voucher.filters.payee_type'),
                'value' => PaymentVoucher::payeeTypeLabel((string) $filters['payee_type']),
                'removeUrl' => $pvBuildRemoveUrl(['payee_type']),
            ];
        }
        if (! empty($selectedPayeeDepartment)) {
            $pvActiveChips[] = [
                'key' => 'payee_department',
                'label' => __('departments.filters.payee_department_label'),
                'value' => $selectedPayeeDepartment->name,
                'removeUrl' => $pvBuildRemoveUrl(['payee_department']),
            ];
        }
        if (! empty($filters['date_from']) || ! empty($filters['date_to'])) {
            $pvDateValue = ! empty($filters['date_from']) && ! empty($filters['date_to'])
                ? $filters['date_from'].' - '.$filters['date_to']
                : (string) ($filters['date_from'] ?: $filters['date_to']);
            $pvActiveChips[] = [
                'key' => 'date_range',
                'label' => __('payment_voucher.filters.date_range'),
                'value' => $pvDateValue,
                'removeUrl' => $pvBuildRemoveUrl(['date_from', 'date_to']),
            ];
        }
        $hasActiveFilters = count($pvActiveChips) > 0;
    @endphp

    <x-ui.data-table
        :title="__('payment_voucher.list.table_title')"
        :description="__('payment_voucher.list.summary', ['count' => $vouchers->total()])"
        :empty="$vouchers->isEmpty()"
        :scrollLabel="__('payment_voucher.table.scroll_label')"
    >
        <x-slot:filters>
            <x-ui.filter-bar
                id="pvFilterForm"
                :action="$pvResetUrl"
                :aria-label="__('payment_voucher.title')"
                variant="embedded"
                :server-tabs="true"
                advanced-id="pvMoreFilters"
                :advanced-count="$pvAdvancedCount"
                :advanced-open="$pvAdvancedCount > 0"
                :has-active-filters="$hasActiveFilters"
                :reset-url="$pvResetUrl"
                :reset-label="__('payment_voucher.actions.reset_filters')"
                :submit-label="__('payment_voucher.actions.apply_filters')"
            >
                <x-slot:hidden>
                    <input type="hidden" name="tab" value="vouchers">
                </x-slot:hidden>

                <x-slot:search>
                    <label for="pv-filter-q" class="tw:sr-only">{{ __('payment_voucher.filters.search') }}</label>
                    <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                    <input
                        id="pv-filter-q"
                        type="search"
                        name="q"
                        value="{{ $filters['q'] ?? '' }}"
                        placeholder="{{ __('payment_voucher.filters.search_placeholder') }}"
                        maxlength="120"
                        autocomplete="off"
                        class="ui-input ui-input--sm ui-filter-bar__search-input"
                    >
                </x-slot:search>

                <x-slot:filters>
                    <label for="pv-filter-status" class="tw:sr-only">{{ __('payment_voucher.filters.status') }}</label>
                    <select
                        id="pv-filter-status"
                        name="status"
                        class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[160px]"
                    >
                        <option value="">{{ __('payment_voucher.filters.all_statuses') }}</option>
                        @foreach(PaymentVoucher::STATUSES as $status)
                            <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>
                                {{ StatusHelper::localFinanceLabel($status) }}
                            </option>
                        @endforeach
                    </select>

                    <label for="pv-filter-dept" class="tw:sr-only">{{ __('payment_voucher.filters.department') }}</label>
                    <select
                        id="pv-filter-dept"
                        name="department"
                        class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[160px]"
                    >
                        <option value="">{{ __('payment_voucher.filters.all_departments') }}</option>
                        @foreach(PaymentVoucher::DEPARTMENTS as $dept)
                            <option value="{{ $dept }}" @selected(($filters['department'] ?? '') === $dept)>
                                {{ PaymentVoucher::departmentLabel($dept) }}
                            </option>
                        @endforeach
                    </select>
                </x-slot:filters>

                <x-slot:advanced>
                    <div>
                        <label for="pv-filter-payee" class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">
                            {{ __('payment_voucher.filters.payee_type') }}
                        </label>
                        <select
                            id="pv-filter-payee"
                            name="payee_type"
                            class="ui-select ui-select--sm tw:w-full"
                        >
                            <option value="">{{ __('payment_voucher.filters.all_payee_types') }}</option>
                            @foreach(PaymentVoucher::PAYEE_TYPES as $payeeType)
                                <option value="{{ $payeeType }}" @selected(($filters['payee_type'] ?? '') === $payeeType)>
                                    {{ PaymentVoucher::payeeTypeLabel($payeeType) }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="pv-filter-payee-dept" class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">
                            {{ __('departments.filters.payee_department_label') }}
                        </label>
                        <select
                            id="pv-filter-payee-dept"
                            name="payee_department"
                            class="ui-select ui-select--sm tw:w-full"
                        >
                            <option value="">{{ __('departments.filters.all_payee_departments') }}</option>
                            @foreach(($filterDepartments ?? collect()) as $deptOption)
                                <option value="{{ $deptOption->hash }}" @selected(($selectedPayeeDepartment?->id ?? null) === $deptOption->id)>
                                    {{ $deptOption->name }}@if(! $deptOption->is_active) ({{ __('departments.status.inactive') }})@endif
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <span class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">
                            {{ __('payment_voucher.filters.date_range') }}
                        </span>
                        <x-ui.date-range-picker
                            id="pv-filter-date-range"
                            startName="date_from"
                            startId="pv-filter-date-from"
                            endName="date_to"
                            endId="pv-filter-date-to"
                            :startValue="$filters['date_from'] ?? null"
                            :endValue="$filters['date_to'] ?? null"
                            compact
                            class="tw:w-full"
                        />
                    </div>
                </x-slot:advanced>

                <x-slot:chips>
                    <x-ui.filter-chips :items="$pvActiveChips" :clear-url="$pvResetUrl" :server-tabs="true" />
                </x-slot:chips>
            </x-ui.filter-bar>
        </x-slot:filters>

        <x-slot:emptyState>
            <x-ui.empty-state
                icon="receipt"
                :title="__('payment_voucher.list.empty')"
                :actionUrl="route($routePrefix.'.create')"
                :actionText="__('payment_voucher.list.empty_action')"
            />
        </x-slot:emptyState>

        <x-slot:cards>
            @foreach($vouchers as $voucher)
                <article class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-2.5">
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                        <div class="tw:min-w-0">
                            <a href="{{ route($routePrefix.'.show', $voucher) }}" class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-primary tw:no-underline tw:hover:underline">
                                {{ $voucher->voucher_number }}
                            </a>
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">
                                {{ PaymentVoucher::departmentLabel($voucher->source_department) }} · {{ $regionalFormatter->date($voucher->voucher_date, 'human') ?? '-' }}
                            </p>
                        </div>
                        <x-ui.status-chip :tone="StatusHelper::localFinanceTone($voucher->status)">
                            {{ StatusHelper::localFinanceLabel($voucher->status) }}
                        </x-ui.status-chip>
                    </div>

                    <div class="tw:min-w-0">
                        <div class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $voucher->payee_name_snapshot }}</div>
                        <div class="tw:text-ui-xs tw:text-on-surface-variant">
                            {{ PaymentVoucher::payeeTypeLabel($voucher->payee_type) }}
                            @if($voucher->payee_department_snapshot)
                                · {{ $voucher->payee_department_snapshot }}
                            @endif
                            @if($voucher->reference_number)
                                · {{ __('payment_voucher.table.reference_prefix') }} {{ $voucher->reference_number }}
                            @endif
                        </div>
                    </div>

                    <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2.5">
                        <span class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-on-surface">
                            Rp {{ $regionalFormatter->money($voucher->net_amount, 2) }}
                        </span>
                        <div class="tw:flex tw:items-center tw:gap-1.5">
                            <x-ui.row-action
                                :href="route($routePrefix.'.print', $voucher)"
                                target="_blank"
                                rel="noopener"
                                tone="neutral"
                                icon="printer"
                                :label="__('payment_voucher.actions.print_pdf')"
                                :context="$voucher->voucher_number"
                            />
                            <x-ui.row-action
                                :href="route($routePrefix.'.show', $voucher)"
                                :context="$voucher->voucher_number"
                            />
                        </div>
                    </div>
                </article>
            @endforeach
        </x-slot:cards>

        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
            <thead>
                <tr>
                    <th scope="col">{{ __('payment_voucher.labels.voucher_number') }}</th>
                    <th scope="col">{{ __('payment_voucher.labels.payee') }}</th>
                    <th scope="col">{{ __('payment_voucher.labels.department') }}</th>
                    <th scope="col">{{ __('payment_voucher.labels.voucher_date') }}</th>
                    <th scope="col">{{ __('payment_voucher.labels.payment_method') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('payment_voucher.labels.net_amount') }}</th>
                    <th scope="col" class="tw:text-center">{{ __('payment_voucher.labels.status') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($vouchers as $voucher)
                    <tr>
                        <td>
                            <a href="{{ route($routePrefix.'.show', $voucher) }}" class="ui-tabular-nums tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline">
                                {{ $voucher->voucher_number }}
                            </a>
                            @if($voucher->reference_number)
                                <div class="tw:text-ui-xs tw:text-on-surface-variant">
                                    {{ __('payment_voucher.table.reference_prefix') }} {{ $voucher->reference_number }}
                                </div>
                            @endif
                        </td>
                        <td>
                            <div class="tw:font-semibold tw:text-on-surface">{{ $voucher->payee_name_snapshot }}</div>
                            <div class="tw:text-ui-xs tw:text-on-surface-variant">
                                {{ PaymentVoucher::payeeTypeLabel($voucher->payee_type) }}
                                @if($voucher->payee_department_snapshot)
                                    · {{ $voucher->payee_department_snapshot }}
                                @endif
                                @if($voucher->isBankMethod() && $voucher->bank_name_snapshot)
                                    · {{ $voucher->bank_name_snapshot }} {{ $voucher->bank_account_snapshot }}
                                @endif
                            </div>
                        </td>
                        <td>
                            <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                {{ PaymentVoucher::departmentLabel($voucher->source_department) }}
                            </span>
                        </td>
                        <td>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant">
                                {{ $regionalFormatter->date($voucher->voucher_date, 'human') ?? '-' }}
                            </span>
                        </td>
                        <td>
                            <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                {{ $voucher->isBankMethod() ? __('payment_voucher.methods.bank') : __('payment_voucher.methods.kas') }}
                            </span>
                        </td>
                        <td class="tw:text-end ui-tabular-nums tw:font-bold tw:text-on-surface">
                            Rp {{ $regionalFormatter->money($voucher->net_amount, 2) }}
                        </td>
                        <td class="tw:text-center">
                            <x-ui.status-chip :tone="StatusHelper::localFinanceTone($voucher->status)">
                                {{ StatusHelper::localFinanceLabel($voucher->status) }}
                            </x-ui.status-chip>
                        </td>
                        <td class="tw:text-end">
                            <div class="tw:inline-flex tw:items-center tw:justify-end tw:gap-1.5">
                                <x-ui.row-action
                                    :href="route($routePrefix.'.print', $voucher)"
                                    target="_blank"
                                    rel="noopener"
                                    tone="neutral"
                                    icon="printer"
                                    :label="__('payment_voucher.actions.print_pdf')"
                                    :context="$voucher->voucher_number"
                                    :title="__('payment_voucher.actions.print_pdf')"
                                />
                                <x-ui.row-action
                                    :href="route($routePrefix.'.show', $voucher)"
                                    :context="$voucher->voucher_number"
                                />
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if($vouchers->hasPages())
            <x-slot:pagination>
                {{ $vouchers->links() }}
            </x-slot:pagination>
        @endif
    </x-ui.data-table>
@endif
