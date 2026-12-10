@extends('layouts.app')
@section('title', __('payment_voucher.create_page_title'))
@section('page-title', __('payment_voucher.actions.new'))

@section('content')
@php
    use App\Models\GaClaim;
    use App\Models\PaymentVoucher;
    use App\Support\Ga\ClaimRules;

    $duplicatePrefill = array_merge($duplicatePrefill ?? [], $draftPrefill ?? []);
    $resolvedPayeeType = old('payee_type', $initialPayeeType ?? $duplicatePrefill['payee_type'] ?? PaymentVoucher::PAYEE_SUPPLIER);
    $initialSupplierHash = old('payee_supplier_hash', $duplicatePrefill['payee_supplier_hash'] ?? '');
    $initialEmployeeId = old('payee_employee_id', $duplicatePrefill['payee_employee_id'] ?? '');
    $initialEmployeeBankAccountId = old('employee_bank_account_id', $duplicatePrefill['employee_bank_account_id'] ?? '');
    $initialClaimType = old('claim_type', $duplicatePrefill['claim_type'] ?? '');
    $initialDate = old('voucher_date', $defaultDate);
    $initialDpp = old('dpp_amount', $duplicatePrefill['dpp_amount'] ?? '');
    $initialPpn = old('ppn_amount', $duplicatePrefill['ppn_amount'] ?? '0');
    $initialPph = old('pph_amount', $duplicatePrefill['pph_amount'] ?? '0');
    $initialBankFee = old('bank_fee', $duplicatePrefill['bank_fee'] ?? '0');
    $forceBreakdown = $errors->hasAny(['ppn_amount', 'pph_amount', 'bank_fee']);
    $initialEntertainmentItems = ClaimRules::initialEntertainmentItemsForForm(old(), $duplicatePrefill);
    $initialUpdItems = ClaimRules::initialUpdItemsForForm(old(), $duplicatePrefill);
    $initialUpdPeriod = (string) old('upd_period', $duplicatePrefill['upd_period'] ?? substr((string) $defaultDate, 0, 7));
    $prefilledUpdNpk = $duplicatePrefill['upd_npk'] ?? null;
    $initialUpdNpk = (string) old('upd_npk', filled($prefilledUpdNpk) ? $prefilledUpdNpk : ($employeeMap[(string) $initialEmployeeId]['npk'] ?? ''));
    $gaJsLabels = [
        'eventHeading' => __('ga.entertainment.event_heading', ['index' => ':index']),
        'removeEvent' => __('ga.entertainment.remove_event_aria', ['index' => ':index']),
        'eventAdded' => __('ga.entertainment.event_added'),
        'eventRemoved' => __('ga.entertainment.event_removed'),
        'relationAdded' => __('ga.entertainment.relation_added'),
        'relationRemoved' => __('ga.entertainment.relation_removed'),
        'rowLabel' => __('ga.entertainment.row_label'),
        'removeRelation' => __('ga.entertainment.remove_relation'),
        'completenessCount' => __('ga.entertainment.completeness_count'),
        'updRowAdded' => __('ga.upd.row_added'),
        'updRowRemoved' => __('ga.upd.row_removed'),
        'updRemoveRow' => __('ga.upd.remove_row'),
    ];
@endphp

<div class="{{ \App\Support\Ui\Surface::flush() ? 'tw:w-full tw:pb-20' : 'tw:mx-auto tw:w-full tw:max-w-5xl tw:pb-20' }}">
    <x-ui.page-header
        :title="__('payment_voucher.actions.new')"
        :description="__('payment_voucher.list.description')"
        :eyebrow="__('payment_voucher.eyebrow')"
        class="tw:mb-6"
    >
        <x-slot:actions>
            <x-ui.button :href="route($routePrefix.'.index')" size="sm" variant="outline">
                <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                {{ __('payment_voucher.actions.back_list') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <form
        method="POST"
        action="{{ route($routePrefix.'.store') }}"
        enctype="multipart/form-data"
        data-async-submit
        class="tw:grid tw:gap-6"
        x-data="paymentVoucherForm({
            payeeType: @js($resolvedPayeeType),
            supplierHash: @js($initialSupplierHash),
            employeeId: @js((string) $initialEmployeeId),
            employeeBankAccountId: @js((string) $initialEmployeeBankAccountId),
            claimType: @js((string) $initialClaimType),
            dpp: @js((string) $initialDpp),
            ppn: @js((string) $initialPpn),
            pph: @js((string) $initialPph),
            bankFee: @js((string) $initialBankFee),
            forceBreakdown: @js($forceBreakdown),
            supplierMap: @js($supplierMap),
            employeeMap: @js($employeeMap),
        })"
        @change="handleFieldChange($event)"
        @adasi:entertainment-total-change="handleEntertainmentTotal($event.detail)"
        @adasi:upd-total-change="handleUpdTotal($event.detail)"
        @adasi:reveal-field="if (['ppn_amount', 'pph_amount', 'bank_fee'].includes($event.detail?.key)) { showBreakdown = true }"
    >
        @csrf
        @isset($draft)
            <input type="hidden" name="draft" value="{{ $draft->hash }}">
        @endisset
        <input type="hidden" name="payment_method" value="{{ PaymentVoucher::METHOD_BANK }}">

        @if($errors->any())
            <x-ui.alert tone="error" :title="__('js.async_form.errors_title')">
                <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-ui.alert>
        @endif

        {{-- Section 1: Payee & Bank Snapshot --}}
        <x-ui.form-section
            :title="__('payment_voucher.sections.payee')"
            :description="__('payment_voucher.sections.payee_help')"
        >
            <div class="tw:grid tw:gap-4">
                <fieldset class="tw:m-0 tw:border-0 tw:p-0">
                    <legend class="tw:mb-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('payment_voucher.fields.payee_type') }}
                        <span class="tw:text-error" aria-hidden="true">*</span>
                    </legend>
                    <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-2.5">
                        @foreach([
                            PaymentVoucher::PAYEE_SUPPLIER => __('payment_voucher.payee_types.supplier'),
                            PaymentVoucher::PAYEE_EMPLOYEE => __('payment_voucher.payee_types.employee_claim'),
                            PaymentVoucher::PAYEE_MANUAL => __('payment_voucher.payee_types.manual'),
                        ] as $typeValue => $typeLabel)
                            <label
                                class="ui-motion tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-2.5 tw:rounded-ui-sm tw:border tw:px-3.5 tw:py-2.5 tw:text-ui-sm tw:font-semibold"
                                :class="payeeType === @js($typeValue) ? 'tw:border-primary tw:bg-primary-container tw:text-primary-container-foreground' : 'tw:border-outline-strong tw:bg-surface tw:text-on-surface'"
                            >
                                <input
                                    type="radio"
                                    name="payee_type"
                                    value="{{ $typeValue }}"
                                    x-model="payeeType"
                                    class="ui-focus-ring tw:h-4 tw:w-4"
                                >
                                <span>{{ $typeLabel }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('payee_type')
                        <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                    @enderror
                </fieldset>

                {{-- Registered Supplier Select + Authoritative Bank Preview --}}
                <div x-show="payeeType === 'SUPPLIER'" x-cloak class="tw:grid tw:gap-3">
                    <x-ui.searchable-select
                        name="payee_supplier_hash"
                        :label="__('payment_voucher.fields.supplier')"
                        :placeholder="__('payment_voucher.fields.supplier_placeholder')"
                        :emptyMessage="__('payment_voucher.fields.supplier_empty')"
                        :helper="__('payment_voucher.fields.supplier_helper')"
                        :value="$initialSupplierHash"
                        :options="$supplierOptions"
                        showSublabel="true"
                    />

                    <div x-show="selectedSupplier !== null" x-cloak aria-live="polite">
                        <template x-if="selectedSupplier">
                            <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3.5 tw:grid tw:gap-1.5 tw:text-ui-xs">
                                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                                    <span class="tw:font-semibold tw:text-on-surface" x-text="selectedSupplier.name"></span>
                                    <span class="tw:text-on-surface-variant">
                                        NPWP: <span class="ui-tabular-nums tw:font-semibold tw:text-on-surface" x-text="selectedSupplier.npwp"></span>
                                    </span>
                                </div>
                                <template x-if="selectedSupplier.has_verified_bank">
                                    <div class="tw:text-on-surface-variant">
                                        <span class="tw:font-semibold tw:text-on-surface" x-text="selectedSupplier.bank_name"></span>
                                        · <span class="ui-tabular-nums" x-text="selectedSupplier.account_number"></span>
                                        (<span x-text="selectedSupplier.account_holder_name"></span>)
                                    </div>
                                </template>
                                <template x-if="!selectedSupplier.has_verified_bank">
                                    <div class="tw:text-error tw:font-semibold">
                                        {{ __('payment_voucher.labels.bank_preview_missing') }}
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                </div>

                {{-- Active Employee Select + GA Claim Type --}}
                <div x-show="payeeType === 'EMPLOYEE'" x-cloak class="tw:grid tw:gap-3">
                    <div class="tw:rounded-ui-sm tw:border tw:border-primary/20 tw:bg-primary/5 tw:p-3 tw:flex tw:items-start tw:gap-2.5 tw:text-ui-xs tw:text-on-surface">
                        <x-ui.icon name="info" size="sm" class="tw:text-primary tw:shrink-0 tw:mt-0.5" />
                        <span>{{ __('payment_voucher.labels.employee_claim_flow_notice') }}</span>
                    </div>

                    <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-2 tw:items-start tw:gap-4">
                        <x-ui.searchable-select
                            name="payee_employee_id"
                            :label="__('payment_voucher.fields.employee')"
                            :placeholder="__('payment_voucher.fields.employee_placeholder')"
                            :emptyMessage="__('payment_voucher.fields.employee_empty')"
                            :helper="__('payment_voucher.fields.employee_helper')"
                            :value="(string) $initialEmployeeId"
                            :options="$employeeOptions"
                            showSublabel="true"
                        />

                        <div class="tw:grid tw:content-start tw:gap-1.5">
                            <label for="pv-claim-type" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('ga.labels.claim_type') }}
                                <span class="tw:text-error" aria-hidden="true">*</span>
                            </label>
                            <select
                                id="pv-claim-type"
                                name="claim_type"
                                x-model="claimType"
                                class="ui-select tw:min-h-[var(--ui-control-height-md)] @error('claim_type') is-invalid @enderror"
                                @error('claim_type') aria-invalid="true" aria-describedby="pv-claim-type-error" @enderror
                            >
                                <option value="">{{ __('ga.form.type_option') }}</option>
                                @foreach($claimTypeOptions as $opt)
                                    <option value="{{ $opt['value'] }}" @selected($initialClaimType === $opt['value'])>
                                        {{ $opt['label'] }}
                                    </option>
                                @endforeach
                            </select>
                            @error('claim_type')
                                <p id="pv-claim-type-error" class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div x-show="selectedEmployeeOpenAdvance.has_open" x-cloak aria-live="polite">
                        <x-ui.alert tone="warning" :title="__('ga.advance.open_warning_title')">
                            <span x-text="@js(__('ga.advance.open_employee_notice', ['count' => '__COUNT__', 'numbers' => '__NUMBERS__']))
                                .replace('__COUNT__', String(selectedEmployeeOpenAdvance.count))
                                .replace('__NUMBERS__', selectedEmployeeOpenAdvance.numbers.join(', '))"></span>
                        </x-ui.alert>
                    </div>

                    <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0" x-show="isEmployeeClaim && claimType === @js(\App\Models\GaClaim::TYPE_ADVANCE_PAYMENT)" x-cloak x-bind:disabled="!(isEmployeeClaim && claimType === @js(\App\Models\GaClaim::TYPE_ADVANCE_PAYMENT))">
                        <legend class="tw:mb-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.advance.category') }} <span class="tw:text-error" aria-hidden="true">*</span></legend>
                        <div class="tw:flex tw:flex-wrap tw:gap-4">
                            @foreach(\App\Models\GaClaim::ADVANCE_CATEGORIES as $category)
                                <label class="tw:inline-flex tw:items-center tw:gap-2 tw:text-ui-sm tw:text-on-surface">
                                    <input type="radio" name="advance_category" value="{{ $category }}" required @checked(old('advance_category', $duplicatePrefill['advance_category'] ?? '') === $category)>
                                    {{ \App\Models\GaClaim::advanceCategoryLabel($category) }}
                                </label>
                            @endforeach
                        </div>
                        <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.advance.category_help') }}</p>
                    </fieldset>

                    <div x-show="selectedEmployee && selectedEmployee.dept_head && selectedEmployeeRequiresDeptHead" x-cloak aria-live="polite">
                        <template x-if="selectedEmployee && selectedEmployee.dept_head && !selectedEmployee.dept_head.is_valid">
                            <div class="tw:rounded-ui-sm tw:border tw:border-error/30 tw:bg-error/10 tw:p-3 tw:text-ui-xs tw:text-error">
                                <span x-text="selectedEmployee.dept_head.has_head ? @js(__('ga.advance.dept_head_inactive')) : @js(__('ga.advance.dept_head_required'))"></span>
                            </div>
                        </template>
                        <template x-if="selectedEmployee && selectedEmployee.dept_head && selectedEmployee.dept_head.is_valid && selectedEmployee.dept_head.is_self_head">
                            <div class="tw:rounded-ui-sm tw:border tw:border-primary/25 tw:bg-primary/5 tw:p-3 tw:text-ui-xs tw:text-on-surface">
                                <span x-text="@js(__('ga.advance.dept_head_escalation_notice', ['department' => '__DEPT__'])).replace('__DEPT__', selectedEmployee.dept_head.department_name || '-')"></span>
                            </div>
                        </template>
                        <template x-if="selectedEmployee && selectedEmployee.dept_head && selectedEmployee.dept_head.is_valid && !selectedEmployee.dept_head.is_self_head">
                            <div class="tw:rounded-ui-sm tw:border tw:border-warning/30 tw:bg-warning/10 tw:p-3 tw:text-ui-xs tw:text-on-surface">
                                <span x-text="@js(__('ga.advance.dept_head_target_notice', ['department' => '__DEPT__', 'head' => '__HEAD__'])).replace('__DEPT__', selectedEmployee.dept_head.department_name || '-').replace('__HEAD__', selectedEmployee.dept_head.head_name || '-')"></span>
                                <span class="tw:block tw:mt-0.5 tw:text-on-surface-variant" x-show="isAdvanceEmployeeClaim">{{ __('ga.form.advance_pending_hint') }}</span>
                            </div>
                        </template>
                    </div>

                    <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0" x-show="isEntertainmentEmployeeClaim" x-cloak x-bind:disabled="!isEntertainmentEmployeeClaim">
                        <legend class="tw:mb-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.entertainment.section_event') }}</legend>
                        <div x-data="gaClaimForm({
                            claimType: @js(GaClaim::TYPE_ENTERTAINMENT_SALES),
                            otherType: @js((string) config('ga_claims.entertainment_other_type', 'other')),
                            items: @js($initialEntertainmentItems),
                            maxItems: @js((int) config('ga_claims.max_entertainment_items', 25)),
                            maxRelations: @js((int) config('ga_claims.max_relations', 20)),
                            relationSearchUrl: @js(route($routePrefix.'.relations.search')),
                            relationAllowCustom: true,
                            labels: @js($gaJsLabels)
                        })"
                            x-on:input.debounce.200ms="refresh()"
                            x-on:change="$event.target.name === 'relation_lookup' ? pickSuggestion($event) : refresh()">
                            @include('ga.claims.partials.entertainment-fields', [
                                'prefill' => $duplicatePrefill,
                                'idPrefix' => 'pv-ent',
                                'valueName' => null,
                                'showDescriptionField' => false,
                                'relationSearchUrl' => route($routePrefix.'.relations.search'),
                                'relationAllowCustom' => true,
                                'today' => $defaultDate,
                            ])
                        </div>
                    </fieldset>

                    <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0" x-show="isUpdEmployeeClaim" x-cloak x-bind:disabled="!isUpdEmployeeClaim">
                        <legend class="tw:mb-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.upd.section_title') }}</legend>
                        <div x-data="gaClaimForm({
                            claimType: @js(GaClaim::TYPE_UPD_EMPLOYEE),
                            updPeriod: @js($initialUpdPeriod),
                            updNpk: @js($initialUpdNpk),
                            updItems: @js($initialUpdItems),
                            defaultDate: @js((string) $defaultDate),
                            labels: @js($gaJsLabels)
                        })"
                            x-on:input.debounce.200ms="refresh()"
                            x-on:change="refresh()">
                            @include('ga.claims.partials.upd-fields', [
                                'prefill' => $duplicatePrefill,
                                'idPrefix' => 'pv-upd',
                                'valueName' => null,
                                'showDescriptionField' => false,
                                'today' => $defaultDate,
                            ])
                        </div>
                    </fieldset>

                    <template x-if="selectedEmployeeBankAccounts.length === 1">
                        <input
                            type="hidden"
                            name="employee_bank_account_id"
                            :value="selectedEmployeeBankAccounts[0].id"
                            :disabled="!isEmployeeClaim"
                        >
                    </template>

                    <div x-show="selectedEmployeeBankAccounts.length > 1" x-cloak class="tw:grid tw:content-start tw:gap-1.5">
                        <label for="pv-employee-bank-account" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('ga.bank_accounts.destination_account') }}
                            <span class="tw:text-error" aria-hidden="true">*</span>
                        </label>
                        <select
                            id="pv-employee-bank-account"
                            name="employee_bank_account_id"
                            x-model="employeeBankAccountId"
                            :disabled="!isEmployeeClaim || selectedEmployeeBankAccounts.length <= 1"
                            class="ui-select tw:min-h-[var(--ui-control-height-md)] @error('employee_bank_account_id') is-invalid @enderror"
                            @error('employee_bank_account_id') aria-invalid="true" aria-describedby="pv-employee-bank-account-error" @enderror
                        >
                            <template x-for="acc in selectedEmployeeBankAccounts" :key="acc.id">
                                <option
                                    :value="acc.id"
                                    :selected="String(acc.id) === String(employeeBankAccountId)"
                                    x-text="`${acc.bank_name} · ${acc.account_number} (${acc.account_holder_name})${acc.label ? ' [' + acc.label + ']' : ''}${acc.is_primary ? ' (' + @js(__('ga.bank_accounts.primary_badge')) + ')' : ''}`"
                                ></option>
                            </template>
                        </select>
                        @error('employee_bank_account_id')
                            <p id="pv-employee-bank-account-error" class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div x-show="selectedEmployee !== null" x-cloak aria-live="polite">
                        <template x-if="selectedEmployee">
                            <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3.5 tw:grid tw:gap-1 tw:text-ui-xs">
                                <div class="tw:font-semibold tw:text-on-surface">
                                    <span x-text="selectedEmployee.name"></span> · <span x-text="selectedEmployee.department"></span>
                                </div>
                                <div class="tw:text-on-surface-variant" x-show="selectedEmployeeBankAccount">
                                    <span class="tw:font-semibold tw:text-on-surface" x-text="selectedEmployeeBankAccount?.bank_name"></span>
                                    · <span class="ui-tabular-nums" x-text="selectedEmployeeBankAccount?.account_number"></span>
                                    (<span x-text="selectedEmployeeBankAccount?.account_holder_name"></span>)
                                    <template x-if="selectedEmployeeBankAccount?.label">
                                        <span class="tw:ms-1 tw:inline-flex tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:bg-surface tw:border tw:border-outline-variant tw:text-on-surface" x-text="selectedEmployeeBankAccount.label"></span>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

                {{-- Manual Payee Inputs (Bank always mandatory) --}}
                <div x-show="payeeType === 'MANUAL'" x-cloak class="tw:grid tw:grid-cols-1 tw:md:grid-cols-2 tw:items-start tw:gap-4">
                    <x-ui.input
                        name="payee_name"
                        :label="__('payment_voucher.fields.payee_name')"
                        :placeholder="__('payment_voucher.fields.payee_name_placeholder')"
                        :value="$duplicatePrefill['payee_name'] ?? null"
                        maxlength="160"
                    />
                    <x-ui.input
                        name="npwp"
                        :label="__('payment_voucher.fields.npwp')"
                        :placeholder="__('payment_voucher.fields.npwp_placeholder')"
                        :value="$duplicatePrefill['npwp'] ?? null"
                        maxlength="32"
                    />

                    <div class="tw:md:col-span-2">
                        <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-3 tw:items-start tw:gap-4">
                            <x-ui.searchable-select
                                name="bank_name"
                                :label="__('payment_voucher.fields.bank_name')"
                                :placeholder="__('payment_voucher.fields.bank_placeholder')"
                                :searchPlaceholder="__('payment_voucher.fields.bank_search')"
                                :value="$duplicatePrefill['bank_name'] ?? null"
                                :options="$bankOptions"
                                allowCustom="true"
                            />
                            <x-ui.input
                                name="account_number"
                                :label="__('payment_voucher.fields.account_number')"
                                :value="$duplicatePrefill['account_number'] ?? null"
                                inputmode="numeric"
                                autocomplete="off"
                                autocorrect="off"
                                spellcheck="false"
                                maxlength="50"
                                class="ui-tabular-nums"
                            />
                            <x-ui.input
                                name="account_holder_name"
                                :label="__('payment_voucher.fields.account_holder')"
                                :value="$duplicatePrefill['account_holder_name'] ?? null"
                                maxlength="150"
                            />
                        </div>
                    </div>
                </div>

                {{-- Company Header Branch Selection --}}
                <div class="tw:border-t tw:border-outline-variant tw:pt-4">
                    <x-payment.branch-header-picker
                        mode="form"
                        :selected="$duplicatePrefill['company_branch'] ?? null"
                        id-prefix="pv-branch"
                    />
                </div>

                {{-- Fixed Bank Transfer Indicator & Date --}}
                <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-2 tw:items-start tw:gap-4 tw:border-t tw:border-outline-variant tw:pt-4">
                    <div class="tw:grid tw:content-start tw:gap-1.5">
                        <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('payment_voucher.fields.payment_method') }}
                        </span>
                        <div class="ui-control-readout tw:flex tw:min-h-[var(--ui-control-height-md)] tw:items-center tw:justify-between tw:gap-2.5 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3 tw:py-1">
                            <div class="tw:flex tw:items-center tw:gap-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                <x-ui.icon name="building-2" size="sm" class="tw:text-primary" />
                                <span>{{ __('payment_voucher.methods.bank') }}</span>
                            </div>
                            <x-ui.status-chip tone="info">{{ __('payment_voucher.labels.bank_standard_badge') }}</x-ui.status-chip>
                        </div>
                        @error('payment_method')
                            <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <x-ui.date-picker
                        name="voucher_date"
                        :label="__('payment_voucher.fields.voucher_date')"
                        :value="$initialDate"
                        required
                    />
                </div>
            </div>
        </x-ui.form-section>

        {{-- Section 2: Voucher / Claim Information & Purpose --}}
        <x-ui.form-section
            :title="__('payment_voucher.sections.details')"
            :description="__('payment_voucher.sections.details_help')"
        >
            <div class="tw:grid tw:gap-4">
                <div x-show="!isEmployeeClaim" x-cloak>
                    <x-ui.input
                        name="reference_number"
                        :label="__('payment_voucher.fields.reference_number')"
                        :placeholder="__('payment_voucher.fields.reference_placeholder')"
                        :value="$duplicatePrefill['reference_number'] ?? null"
                        maxlength="120"
                    />
                </div>

                <x-ui.textarea
                    name="description"
                    :label="__('payment_voucher.fields.description')"
                    :placeholder="__('payment_voucher.fields.description_placeholder')"
                    :value="$duplicatePrefill['description'] ?? null"
                    rows="3"
                    maxlength="1000"
                    x-bind:required="!isEntertainmentEmployeeClaim && !isUpdEmployeeClaim"
                />

                <div x-show="!isEmployeeClaim" x-cloak>
                    <x-ui.textarea
                        name="notes"
                        :label="__('payment_voucher.fields.notes')"
                        :placeholder="__('payment_voucher.fields.notes_placeholder')"
                        :value="$duplicatePrefill['notes'] ?? null"
                        rows="2"
                        maxlength="1000"
                    />
                </div>
            </div>
        </x-ui.form-section>

        {{-- Section 3: Payment Amount & Breakdown --}}
        <x-ui.form-section
            :title="__('payment_voucher.sections.amounts')"
            :description="__('payment_voucher.sections.amounts_help')"
        >
            <x-slot:actions>
                <button
                    type="button"
                    x-show="!isEmployeeClaim"
                    x-cloak
                    @click="showBreakdown = !showBreakdown"
                    :aria-expanded="showBreakdown"
                    aria-controls="pv-tax-breakdown-fields"
                    class="ui-focus-ring tw:min-h-9 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-3 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container"
                >
                    <span x-text="showBreakdown ? @js(__('payment_voucher.actions.toggle_breakdown_hide')) : @js(__('payment_voucher.actions.toggle_breakdown_show'))"></span>
                </button>
            </x-slot:actions>

            <div class="tw:grid tw:gap-4">
                <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-2 tw:items-start tw:gap-4">
                    <div class="tw:grid tw:content-start tw:gap-1.5">
                        <label for="pv-dpp-amount" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            <span x-text="isEmployeeClaim ? @js(__('ga.form.amount')) : @js(__('payment_voucher.fields.dpp_amount'))"></span>
                            <span class="tw:text-error" aria-hidden="true">*</span>
                        </label>
                        <input
                            id="pv-dpp-amount"
                            name="dpp_amount"
                            type="number"
                            step="0.01"
                            min="0.01"
                            value="{{ $initialDpp }}"
                            x-model="dpp"
                            x-bind:readonly="isEntertainmentEmployeeClaim || isUpdEmployeeClaim"
                            required
                            data-unit="IDR"
                            class="ui-input ui-tabular-nums tw:min-h-[var(--ui-control-height-md)] @error('dpp_amount') is-invalid @enderror"
                            :class="(isEntertainmentEmployeeClaim || isUpdEmployeeClaim) ? 'tw:bg-surface-container' : ''"
                            @error('dpp_amount') aria-invalid="true" aria-describedby="pv-dpp-error" @enderror
                        >
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" x-show="isEntertainmentEmployeeClaim" x-cloak>
                            {{ __('ga.entertainment.total_synced_hint') }}
                        </p>
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" x-show="isUpdEmployeeClaim" x-cloak>
                            {{ __('ga.upd.total_synced_hint') }}
                        </p>
                        @error('dpp_amount')
                            <p id="pv-dpp-error" class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="tw:grid tw:content-start tw:gap-1.5">
                        <span id="pv-net-amount-label" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('payment_voucher.fields.net_amount') }}
                        </span>
                        <output aria-labelledby="pv-net-amount-label" aria-live="polite" aria-atomic="true" class="ui-control-readout ui-tabular-nums tw:flex tw:min-h-[var(--ui-control-height-md)] tw:items-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3 tw:py-1 tw:text-ui-sm tw:font-bold" :class="totals.isPositive ? 'tw:text-on-surface' : 'tw:text-error'">
                            Rp&nbsp;<span x-text="formattedNet">0,00</span>
                        </output>
                    </div>
                </div>

                <div id="pv-tax-breakdown-fields" x-show="!isEmployeeClaim && showBreakdown" x-cloak class="tw:grid tw:grid-cols-1 tw:md:grid-cols-3 tw:items-start tw:gap-4 tw:border-t tw:border-outline-variant tw:pt-4">
                    <x-ui.input
                        name="ppn_amount"
                        type="number"
                        step="0.01"
                        min="0"
                        :label="__('payment_voucher.fields.ppn_amount')"
                        :value="$initialPpn"
                        x-model="ppn"
                        x-bind:disabled="isEmployeeClaim"
                        data-unit="IDR"
                        class="ui-tabular-nums"
                    />
                    <x-ui.input
                        name="pph_amount"
                        type="number"
                        step="0.01"
                        min="0"
                        :label="__('payment_voucher.fields.pph_amount')"
                        :value="$initialPph"
                        x-model="pph"
                        x-bind:disabled="isEmployeeClaim"
                        data-unit="IDR"
                        class="ui-tabular-nums"
                    />
                    <x-ui.input
                        name="bank_fee"
                        type="number"
                        step="0.01"
                        min="0"
                        :label="__('payment_voucher.fields.bank_fee')"
                        :value="$initialBankFee"
                        x-model="bankFee"
                        x-bind:disabled="isEmployeeClaim"
                        data-unit="IDR"
                        class="ui-tabular-nums"
                    />
                </div>

                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                    {{ __('payment_voucher.labels.server_authority_note') }}
                </p>
            </div>
        </x-ui.form-section>

        {{-- Section 4: Supporting Document (mandatory except Entertainment, UPD Employee/Sales, and Advance Payment) --}}
        <x-ui.form-section
            :title="__('payment_voucher.sections.supporting')"
            :description="__('payment_voucher.sections.supporting_help')"
        >
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" x-show="isSupportingOptionalEmployeeClaim" x-cloak>
                <span x-text="isAdvanceEmployeeClaim ? @js(__('ga.form.digital_supporting_advance_optional_note')) : @js(__('ga.form.digital_supporting_optional_note'))">
                    {{ __('ga.form.digital_supporting_optional_note') }}
                </span>
            </p>
            <x-ui.file-upload
                name="supporting"
                :label="__('payment_voucher.fields.supporting_file')"
                :helper="__('payment_voucher.fields.supporting_formats')"
                accept=".pdf,.jpg,.jpeg,.png,.xlsx,.xls,.doc,.docx"
                :allowedExtensions="['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'doc', 'docx']"
                :maxSizeMb="10"
                :multiple="true"
                :maxFiles="(int) config('ga_claims.evidence_max_files', 5)"
                :existingFiles="$draftFiles ?? []"
                :required="! ($resolvedPayeeType === PaymentVoucher::PAYEE_EMPLOYEE && ! \App\Support\Ga\ClaimRules::requiresSupportingAttachment($initialClaimType))"
                required-when="requiresSupportingDocument"
            />
        </x-ui.form-section>

        <x-ui.action-bar sticky>
            <x-slot:left>
                <x-ui.button :href="route($routePrefix.'.index')" size="md" variant="outline">
                    {{ __('payment_voucher.actions.cancel') }}
                </x-ui.button>
            </x-slot:left>
            <x-slot:right>
                <x-ui.button type="submit" name="intent" value="draft" size="md" variant="secondary" formnovalidate>{{ __('ga.drafts.save') }}</x-ui.button>
                <x-ui.button type="submit" name="intent" value="submit" size="md" variant="primary">
                    <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                    <span x-text="isEmployeeClaim ? @js(__('payment_voucher.actions.submit_employee_claim')) : @js(__('payment_voucher.actions.submit'))">
                        {{ __('payment_voucher.actions.submit') }}
                    </span>
                </x-ui.button>
            </x-slot:right>
        </x-ui.action-bar>
    </form>
</div>
@endsection
