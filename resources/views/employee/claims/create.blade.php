@extends('layouts.app')
@section('title', __('navigation.submit_claim_voucher'))
@section('page-title', __('navigation.submit_claim_voucher'))

@section('content')
@php
    use App\Models\GaClaim;
    use App\Support\Ga\ClaimRules;

    $prefill = (array) ($draft?->payload ?? []);
    $selectedType = (string) old('claim_type', $prefill['claim_type'] ?? '');
    $isAdvanceInitial = $selectedType === GaClaim::TYPE_ADVANCE_PAYMENT;
    $isEntertainmentInitial = $selectedType === GaClaim::TYPE_ENTERTAINMENT_SALES;
    $isUpdInitial = in_array($selectedType, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true);
    $isExpandedInitial = $isEntertainmentInitial || $isUpdInitial;
    $initialEntertainmentItems = ClaimRules::initialEntertainmentItemsForForm(old(), $prefill);
    $initialUpdItems = ClaimRules::initialUpdItemsForForm(old(), $prefill);
    $initialUpdPeriod = (string) old('upd_period', $prefill['upd_period'] ?? substr((string) $defaultDate, 0, 7));
    $prefilledUpdNpk = $prefill['upd_npk'] ?? null;
    $initialUpdNpk = (string) old('upd_npk', filled($prefilledUpdNpk) ? $prefilledUpdNpk : ($employee?->npk ?? ''));
    $deptHeadRequiredTypes = (array) ($deptHeadInfo['required_types'] ?? [GaClaim::TYPE_ADVANCE_PAYMENT]);
    $jsLabels = [
        'eventHeading' => __('ga.entertainment.event_heading', ['index' => ':index']),
        'removeEvent' => __('ga.entertainment.remove_event_aria', ['index' => ':index']),
        'eventAdded' => __('ga.entertainment.event_added'),
        'eventRemoved' => __('ga.entertainment.event_removed'),
        'relationAdded' => __('ga.entertainment.relation_added'),
        'relationRemoved' => __('ga.entertainment.relation_removed'),
        'rowLabel' => __('ga.entertainment.row_label'),
        'removeRelation' => __('ga.entertainment.remove_relation'),
        'completenessCount' => __('ga.entertainment.completeness_count'),
        'eventsUnit' => __('ga.entertainment.events_unit'),
        'relationsUnit' => __('ga.entertainment.relations_unit'),
        'updLineCount' => __('ga.upd.line_count', ['count' => ':count']),
        'updRowHeading' => __('ga.upd.row_heading', ['index' => ':index']),
        'updRowAdded' => __('ga.upd.row_added'),
        'updRowRemoved' => __('ga.upd.row_removed'),
        'updRemoveRow' => __('ga.upd.remove_row'),
        'supportingAdvanceOptionalNote' => __('ga.form.digital_supporting_advance_optional_note'),
        'supportingOptionalNote' => __('ga.form.digital_supporting_optional_note'),
        'confirmTitle' => __('ga.form.confirm_immediate_title'),
        'confirmText' => __('ga.form.confirm_immediate_text'),
        'confirmYes' => __('ga.form.submit_immediate'),
        'confirmAdvanceTitle' => __('ga.form.confirm_advance_title'),
        'confirmAdvanceText' => __('ga.form.confirm_advance_text'),
        'confirmAdvanceYes' => __('ga.form.submit_advance'),
        'confirmNo' => __('local_invoice.actions.cancel'),
    ];
    $claimLayoutConfig = [
        'expanded' => $isExpandedInitial,
        'expandedTypes' => [GaClaim::TYPE_ENTERTAINMENT_SALES, GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES],
    ];
    $gaClaimFormConfig = [
        'claimType' => $selectedType,
        'otherType' => (string) config('ga_claims.entertainment_other_type', 'other'),
        'items' => $initialEntertainmentItems,
        'maxItems' => (int) config('ga_claims.max_entertainment_items', 25),
        'maxRelations' => (int) config('ga_claims.max_relations', 20),
        'relationSearchUrl' => $relationSearchUrl,
        'updPeriod' => $initialUpdPeriod,
        'updNpk' => $initialUpdNpk,
        'updItems' => $initialUpdItems,
        'defaultDate' => (string) $defaultDate,
        'deptHeadRequiredTypes' => $deptHeadRequiredTypes,
        'labels' => $jsLabels,
    ];
@endphp

<div
    class="{{ \App\Support\Ui\Surface::flush() ? 'tw:w-full tw:grid tw:gap-6 tw:pb-20' : 'tw:mx-auto tw:w-full tw:grid tw:gap-6 tw:pb-20 '.($isExpandedInitial ? 'tw:max-w-6xl' : 'tw:max-w-4xl') }}"
    x-data="adasiClaimLayout"
    data-alpine-config="{{ json_encode($claimLayoutConfig, JSON_UNESCAPED_UNICODE) }}"
    @if(! \App\Support\Ui\Surface::flush())
        x-bind:class="containerClass"
    @endif
    x-on:change="handleTypeChange($event)"
>
    <x-ui.page-header
        :title="__('navigation.submit_claim_voucher')"
        :description="__('ga.self_service.create_description')"
        :eyebrow="__('navigation.claim_vouchers')"
    >
        <x-slot:actions>
            @if($draft)
                <form method="POST" action="{{ route($routePrefix.'.drafts.destroy', $draft) }}"
                    data-adasi-confirm-submit="confirm"
                    data-confirm-title="{{ __('ga.drafts.discard') }}"
                    data-confirm-text="{{ __('ga.drafts.discard_confirm') }}"
                    data-confirm-ok="{{ __('ga.drafts.discard') }}"
                    data-confirm-cancel="{{ __('local_invoice.actions.cancel') }}">
                    @csrf
                    @method('DELETE')
                    <x-ui.button type="submit" variant="danger-outline" size="sm">{{ __('ga.drafts.discard') }}</x-ui.button>
                </form>
            @endif
            <x-ui.button :href="route($routePrefix.'.index')" variant="outline" size="sm">
                <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                {{ __('ga.detail.back') }}
            </x-ui.button>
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
        @if($draft)
            <x-ui.alert tone="info">{{ __('ga.drafts.editing', ['time' => $regionalFormatter?->timestamp($draft->updated_at) ?? $draft->updated_at]) }}</x-ui.alert>
        @endif

        <form method="POST" action="{{ route($routePrefix.'.store') }}" enctype="multipart/form-data" data-async-submit
            class="tw:grid tw:gap-6 tw:lg:grid-cols-12 tw:items-start"
            x-data="gaClaimForm"
            x-on:input.debounce.200ms="refresh()"
            x-on:change="handleRelationSearchChange($event)">
            <script type="application/json" data-alpine-config>{!! json_encode($gaClaimFormConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
            @csrf
            @if($draft)
                <input type="hidden" name="draft" value="{{ $draft->hash }}">
            @endif

            <div
                class="tw:grid tw:gap-6 tw:min-w-0 {{ $isEntertainmentInitial ? 'tw:lg:col-span-8' : 'tw:lg:col-span-12' }}"
                x-bind:class="entertainmentColClass"
            >
                <div data-async-error-summary hidden></div>
                @if($errors->any())
                    <x-ui.alert tone="error" data-server-error-summary :title="__('js.async_form.errors_title')">
                        <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </x-ui.alert>
                @endif

                @php
                    $activeBanks = ($activeBankAccounts ?? $employee->activeBankAccounts) ?? collect();
                    $selectedBankId = (string) old(
                        'employee_bank_account_id',
                        $prefill['employee_bank_account_id'] ?? $activeBanks->firstWhere('is_primary', true)?->id ?? $activeBanks->first()?->id ?? ''
                    );
                @endphp
                <x-ui.form-section :title="__('ga.self_service.payee_section')" :description="__('ga.self_service.payee_section_help')">
                    <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3.5 tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-3 tw:text-ui-xs">
                        <div class="tw:min-w-0">
                            <span class="tw:block tw:text-on-surface-variant">{{ __('ga.labels.employee') }}</span>
                            <strong class="tw:block tw:mt-0.5 tw:text-ui-sm tw:text-on-surface">{{ $employee->name }}</strong>
                        </div>
                        <div class="tw:min-w-0">
                            <span class="tw:block tw:text-on-surface-variant">{{ __('ga.upd.npk') }}</span>
                            <strong class="tw:block tw:mt-0.5 tw:text-ui-sm tw:text-on-surface ui-tabular-nums">{{ filled($employee->npk) ? $employee->npk : '-' }}</strong>
                        </div>
                        <div class="tw:min-w-0">
                            <span class="tw:block tw:text-on-surface-variant">{{ __('local_invoice.labels.department') }}</span>
                            <strong class="tw:block tw:mt-0.5 tw:text-ui-sm tw:text-on-surface">{{ $employee->department }}</strong>
                        </div>
                    </div>
                    @if($activeBanks->isEmpty())
                        <x-ui.alert tone="error">{{ __('ga.validation.no_active_bank_account') }}</x-ui.alert>
                    @elseif($activeBanks->count() === 1)
                        @php $onlyBank = $activeBanks->first(); @endphp
                        <input type="hidden" name="employee_bank_account_id" value="{{ $onlyBank->id }}">
                        <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3 tw:text-ui-xs tw:text-on-surface">
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                                <strong>{{ $onlyBank->bank_name }}</strong>
                                <span aria-hidden="true">&middot;</span>
                                <span class="ui-tabular-nums tw:font-semibold">{{ $onlyBank->account_number }}</span>
                                @if($onlyBank->is_primary)
                                    <x-ui.status-chip tone="info">{{ __('ga.bank_accounts.primary_badge') }}</x-ui.status-chip>
                                @endif
                            </div>
                            <div class="tw:mt-0.5 tw:text-on-surface-variant">
                                {{ $onlyBank->account_holder_name }}@if($onlyBank->label) &middot; {{ $onlyBank->label }}@endif
                            </div>
                        </div>
                    @else
                        <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:grid tw:gap-2.5">
                            <legend class="tw:mb-1.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('ga.bank_accounts.select_one_hint') }}</legend>
                            @foreach($activeBanks as $bank)
                                <label class="ui-motion tw:flex tw:min-h-11 tw:items-start tw:gap-3 tw:p-3 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:cursor-pointer tw:hover:bg-surface-low tw:has-[:checked]:border-primary tw:has-[:checked]:bg-primary-container">
                                    <input type="radio" name="employee_bank_account_id" value="{{ $bank->id }}" class="ui-focus-ring tw:mt-0.5 tw:h-4 tw:w-4 tw:shrink-0" @checked($selectedBankId === (string) $bank->id)>
                                    <span class="tw:min-w-0 tw:flex-1 tw:text-ui-xs tw:text-on-surface">
                                        <span class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                                            <strong>{{ $bank->bank_name }}</strong>
                                            <span aria-hidden="true">&middot;</span>
                                            <span class="ui-tabular-nums tw:font-semibold">{{ $bank->account_number }}</span>
                                            @if($bank->is_primary)
                                                <x-ui.status-chip tone="info">{{ __('ga.bank_accounts.primary_badge') }}</x-ui.status-chip>
                                            @endif
                                        </span>
                                        <span class="tw:block tw:mt-0.5 tw:text-on-surface-variant">{{ $bank->account_holder_name }}@if($bank->label) &middot; {{ $bank->label }}@endif</span>
                                    </span>
                                </label>
                            @endforeach
                            @error('employee_bank_account_id')
                                <p class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
                            @enderror
                        </fieldset>
                    @endif
                </x-ui.form-section>

                <x-ui.form-section :title="__('ga.labels.details')" :description="__('ga.self_service.details_help')">
                    <div class="tw:grid tw:gap-4">
                        <x-payment.branch-header-picker
                            mode="form"
                            :selected="$prefill['company_branch'] ?? null"
                            id-prefix="ss-claim-branch"
                        />

                        <div class="tw:grid tw:content-start tw:gap-1.5 tw:sm:max-w-md">
                            <label for="ss-create-claim-type" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('ga.labels.claim_type') }} <span class="tw:text-error" aria-hidden="true">*</span>
                            </label>
                            <select
                                id="ss-create-claim-type"
                                name="claim_type"
                                class="ui-select tw:min-h-[var(--ui-control-height-md)] @error('claim_type') is-invalid @enderror"
                                required
                                x-model="claimType"
                                @error('claim_type') aria-invalid="true" aria-describedby="ss-create-claim-type-error" @enderror
                            >
                                <option value="">{{ __('ga.form.type_option') }}</option>
                                @foreach($claimTypes as $type)
                                    <option value="{{ $type }}" @selected($selectedType === $type)>{{ GaClaim::claimTypeLabel($type) }}</option>
                                @endforeach
                            </select>
                            @error('claim_type')
                                <p id="ss-create-claim-type-error" class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
                            @enderror
                            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" x-show="isEntertainmentOrUpd" x-cloak>{{ __('ga.form.immediate_hint') }}</p>
                            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" x-show="isAdvanceWithDeptHead" x-cloak>{{ __('ga.form.advance_pending_hint') }}</p>
                        </div>

                        @if(isset($deptHeadInfo))
                            <div x-show="requiresDeptHead" x-cloak>
                                @if(! ($deptHeadInfo['is_valid'] ?? false))
                                    <x-ui.alert tone="error">
                                        {{ ($deptHeadInfo['has_head'] ?? false)
                                            ? __('ga.advance.dept_head_inactive_warning', ['department' => $deptHeadInfo['department_name'] ?: '-'])
                                            : __('ga.advance.dept_head_missing_warning', ['department' => $deptHeadInfo['department_name'] ?: '-']) }}
                                    </x-ui.alert>
                                @elseif($deptHeadInfo['is_self_head'] ?? false)
                                    <x-ui.alert tone="info">
                                        {{ __('ga.advance.dept_head_escalation_notice', ['department' => $deptHeadInfo['department_name'] ?: '-']) }}
                                    </x-ui.alert>
                                @else
                                    <x-ui.alert tone="info">
                                        {{ __('ga.advance.dept_head_target_notice', ['department' => $deptHeadInfo['department_name'] ?: '-', 'head' => $deptHeadInfo['head_name'] ?: '-']) }}
                                    </x-ui.alert>
                                @endif
                            </div>
                        @endif

                        @php $openAdvanceList = $openAdvances ?? ($openAdvance ? collect([$openAdvance]) : collect()); @endphp
                        @if($openAdvanceList->isNotEmpty())
                            <div>
                                <x-ui.alert tone="warning" :title="__('ga.advance.open_warning_title')">
                                    <p class="tw:m-0">
                                        {{ __('ga.advance.open_notice', [
                                            'count' => $openAdvanceList->count(),
                                            'number' => $openAdvanceList->first()->claim_number,
                                        ]) }}
                                    </p>
                                    <div class="tw:mt-1.5 tw:flex tw:flex-wrap tw:gap-2">
                                        @foreach($openAdvanceList as $openAdv)
                                            <a href="{{ route($routePrefix.'.show', $openAdv) }}" class="tw:font-semibold tw:underline">
                                                {{ $openAdv->claim_number }}
                                            </a>
                                        @endforeach
                                    </div>
                                </x-ui.alert>
                            </div>
                        @endif

                        <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0" x-show="isAdvance" x-cloak x-bind:disabled="isNotAdvance">
                            <legend class="tw:mb-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.advance.category') }} <span class="tw:text-error" aria-hidden="true">*</span></legend>
                            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-2.5 tw:sm:max-w-md">
                                @foreach(GaClaim::ADVANCE_CATEGORIES as $category)
                                    <label class="ui-motion tw:flex tw:min-h-11 tw:cursor-pointer tw:items-center tw:gap-2.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-3.5 tw:py-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:hover:bg-surface-low tw:has-[:checked]:border-primary tw:has-[:checked]:bg-primary-container tw:has-[:checked]:text-primary-container-foreground">
                                        <input type="radio" name="advance_category" value="{{ $category }}" class="ui-focus-ring tw:h-4 tw:w-4 tw:shrink-0" required @checked(old('advance_category', $prefill['advance_category'] ?? '') === $category)>
                                        <span>{{ GaClaim::advanceCategoryLabel($category) }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @error('advance_category')
                                <p class="ui-field-error tw:m-0 tw:mt-1.5" role="alert">{{ $message }}</p>
                            @enderror
                            <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.advance.category_help') }}</p>
                        </fieldset>

                        <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0 tw:grid tw:gap-4" x-show="isStandardFieldsVisible" x-bind:disabled="isStandardFieldsDisabled">
                            <legend class="tw:sr-only">{{ __('ga.labels.details') }}</legend>
                            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                                <x-ui.date-picker name="claim_date" id="ss-create-claim-date" :label="__('ga.form.event_date')" :value="old('claim_date', $prefill['claim_date'] ?? $defaultDate)" required />
                                <x-ui.input name="amount" type="text" inputmode="decimal" :label="__('ga.form.amount')" :placeholder="__('ga.form.example_amount')" :value="old('amount', $prefill['amount'] ?? '')" required data-format-number="true" data-min-threshold="1000" data-unit="IDR" class="ui-tabular-nums" />
                            </div>
                            <x-ui.textarea
                                name="description"
                                :label="__('ga.form.remarks_label')"
                                :optional-label="__('ga.form.optional')"
                                :helper="__('ga.form.advance_purpose_hint')"
                                helper-when="isAdvance"
                                :helper-visible="$isAdvanceInitial"
                                :placeholder="__('ga.form.description_placeholder')"
                                :value="old('description', $prefill['description'] ?? '')"
                                :required="$isAdvanceInitial"
                                required-when="isAdvance"
                                rows="3"
                                maxlength="1000"
                            />
                        </fieldset>
                    </div>
                </x-ui.form-section>

                <div x-show="isEntertainment" x-cloak>
                    <x-ui.form-section :title="__('ga.entertainment.section_event')">
                        <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0" x-bind:disabled="isNotEntertainment">
                            <legend class="tw:sr-only">{{ __('ga.entertainment.section_event') }}</legend>
                            @include('ga.claims.partials.entertainment-fields', [
                                'prefill' => $prefill,
                                'idPrefix' => 'ss-ent',
                                'valueName' => 'amount',
                                'showDescriptionField' => true,
                                'relationSearchUrl' => $relationSearchUrl,
                                'today' => $defaultDate,
                            ])
                        </fieldset>
                    </x-ui.form-section>
                </div>

                <div x-show="isUpd" x-cloak>
                    <x-ui.form-section :title="__('ga.upd.section_title')">
                        <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0" x-bind:disabled="isNotUpd">
                            <legend class="tw:sr-only">{{ __('ga.upd.section_title') }}</legend>
                            @include('ga.claims.partials.upd-fields', [
                                'prefill' => $prefill,
                                'idPrefix' => 'ss-upd',
                                'valueName' => 'amount',
                                'showDescriptionField' => true,
                                'today' => $defaultDate,
                            ])
                        </fieldset>
                    </x-ui.form-section>
                </div>

                <x-ui.form-section :title="__('ga.labels.supporting_documents')" :description="__('ga.form.digital_supporting_mandatory_note')">
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" x-show="isSupportingOptional" x-cloak>
                        <span x-text="supportingOptionalNote">
                            {{ __('ga.form.digital_supporting_optional_note') }}
                        </span>
                    </p>
                    <x-ui.file-upload
                        name="supporting"
                        :label="__('ga.form.upload_supporting')"
                        :helper="__('ga.form.support_formats')"
                        accept=".pdf,.jpg,.jpeg,.png,.xlsx,.xls,.doc,.docx"
                        :allowedExtensions="['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'doc', 'docx']"
                        :maxSizeMb="10"
                        :multiple="true"
                        :maxFiles="(int) config('ga_claims.evidence_max_files', 5)"
                        :existingFiles="$draftFiles ?? []"
                        :required="\App\Support\Ga\ClaimRules::requiresSupportingAttachment($selectedType)"
                        required-when="!isSupportingOptional"
                    />
                </x-ui.form-section>

                <x-ui.action-bar sticky>
                    <x-slot:left>
                        <x-ui.button :href="route($routePrefix.'.index')" variant="outline" size="md">{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                    </x-slot:left>
                    <x-slot:right>
                        <x-ui.button type="submit" name="intent" value="draft" variant="secondary" size="md" formnovalidate>
                            {{ __('ga.drafts.save') }}
                        </x-ui.button>
                        <x-ui.button type="submit" name="intent" value="submit" variant="primary" size="md" x-on:click="confirmSubmit($event)">
                            <x-slot:leading><x-ui.icon name="send" size="sm" /></x-slot:leading>
                            <span x-show="isNotImmediate">{{ __('payment_voucher.actions.submit_employee_claim') }}</span>
                            <span x-show="isEntertainmentOrUpd" x-cloak>{{ __('ga.form.submit_immediate') }}</span>
                            <span x-show="isAdvance" x-cloak>{{ __('ga.form.submit_advance') }}</span>
                        </x-ui.button>
                    </x-slot:right>
                </x-ui.action-bar>
            </div>

            <aside class="tw:min-w-0 tw:lg:col-span-4 tw:lg:sticky tw:self-start" style="top: calc(var(--topbar-height, 56px) + 1.25rem)"
                x-show="isEntertainment" x-cloak aria-labelledby="nominative-completeness-title">
                @include('ga.claims.partials.completeness-panel', ['panelId' => 'nominative-completeness'])
            </aside>
        </form>
    @endif
</div>
@endsection
