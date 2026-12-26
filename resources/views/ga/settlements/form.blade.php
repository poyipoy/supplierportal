@extends('layouts.app')
@section('title', __('ga.settlement.title'))
@section('page-title', __('ga.settlement.title'))

@section('content')
@php
    use App\Models\GaClaim;
    use App\Support\Ga\ClaimRules;

    $isEntertainment = $claim->advance_category === GaClaim::ADVANCE_ENTERTAINMENT;
    $initialEntertainmentItems = $isEntertainment ? ClaimRules::initialEntertainmentItemsForForm(old(), $prefill) : [];
    $formatter = $regionalFormatter ?? null;
    $money = fn ($v) => 'Rp '.$regionalFormatter->money((string) $v, 2);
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
        'outcomeRefund' => __('ga.settlement.outcome_refund'),
        'outcomeShortfall' => __('ga.settlement.outcome_shortfall'),
        'outcomeBalanced' => __('ga.settlement.outcome_balanced'),
        'outcomePending' => __('ga.settlement.outcome_pending'),
        'confirmTitle' => __('ga.settlement.submit'),
        'confirmText' => __('ga.settlement.submit_shortfall_confirm'),
        'confirmYes' => __('ga.settlement.submit'),
        'confirmNo' => __('local_invoice.actions.cancel'),
    ];
    $selectedBank = (string) old('shortfall_bank_account_id', $prefill['shortfall_bank_account_id'] ?? $claim->employee_bank_account_id);
@endphp

<div class="{{ \App\Support\Ui\Surface::flush() ? 'tw:w-full tw:grid tw:gap-6 tw:pb-20' : 'tw:mx-auto tw:w-full '.($isEntertainment ? 'tw:max-w-6xl' : 'tw:max-w-4xl').' tw:grid tw:gap-6 tw:pb-20' }}">
    <x-ui.page-header :title="__('ga.settlement.title')" :description="$claim->claim_number.' · '.$claim->typeDisplay()" :eyebrow="__('navigation.claim_vouchers')">
        <x-slot:status>
            @if($settlement)
                <x-ui.status-chip :tone="$settlement->statusEnum()->tone()">{{ $settlement->statusEnum()->label() }}</x-ui.status-chip>
            @endif
        </x-slot:status>
        <x-slot:actions>
            @if(! empty($voucherPrintUrl) && $claim->paymentVoucher)
                <x-payment.branch-header-picker
                    mode="print-toolbar"
                    :selected="$claim->paymentVoucher->resolvedCompanyBranch()"
                    :print-url="$voucherPrintUrl"
                    :download-url="$voucherPrintUrl"
                    :print-label="__('ga.settlement.download_advance_voucher').' ('.$claim->paymentVoucher->voucher_number.')'"
                    print-variant="outline"
                    id-prefix="settlement-advance-branch"
                />
            @endif
            @if($discardUrl)
                <form method="POST" action="{{ $discardUrl }}"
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
            <x-ui.button :href="$backUrl" variant="outline" size="sm">
                <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                {{ __('ga.detail.back') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if($settlement?->revision_reason)
        <x-ui.alert tone="warning" :title="__('ga.settlement.events.revision_requested')">{{ $settlement->revision_reason }}</x-ui.alert>
    @endif

    @php
        $settlementFormConfig = [
            'advanceAmount' => (string) $claim->amount,
            'realization' => (string) old('realization_amount', $prefill['realization_amount'] ?? ''),
            'isEntertainment' => $isEntertainment,
            'otherType' => (string) config('ga_claims.entertainment_other_type', 'other'),
            'items' => $initialEntertainmentItems,
            'maxItems' => (int) config('ga_claims.max_entertainment_items', 25),
            'maxRelations' => (int) config('ga_claims.max_relations', 20),
            'relationSearchUrl' => $relationSearchUrl,
            'labels' => $jsLabels,
        ];
    @endphp
    <form method="POST" action="{{ $storeUrl }}" enctype="multipart/form-data" data-async-submit
        class="tw:grid tw:gap-6 tw:lg:grid-cols-12 tw:items-start"
        x-data="gaSettlementForm"
        x-on:input.debounce.200ms="refresh()"
        x-on:change="handleRelationSearchChange($event)">
        <script type="application/json" data-alpine-config>{!! json_encode($settlementFormConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
        @csrf

        <div class="tw:grid tw:gap-6 {{ $isEntertainment ? 'tw:lg:col-span-8' : 'tw:lg:col-span-12' }} tw:min-w-0">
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

            <x-ui.form-section :title="__('ga.settlement.reference')">
                <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:sm:grid-cols-4 tw:gap-3 tw:text-ui-xs">
                    <div><dt class="tw:text-on-surface-variant">{{ __('ga.advance.category') }}</dt><dd class="tw:m-0 tw:font-semibold">{{ GaClaim::advanceCategoryLabel($claim->advance_category) }}</dd></div>
                    <div><dt class="tw:text-on-surface-variant">{{ __('ga.labels.employee') }}</dt><dd class="tw:m-0 tw:font-semibold">{{ $claim->employee?->name }}</dd></div>
                    <div><dt class="tw:text-on-surface-variant">{{ __('ga.advance.disbursed_on') }}</dt><dd class="tw:m-0 tw:font-semibold">{{ $formatter?->date($claim->disbursedOn()) ?? '-' }}</dd></div>
                    <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.advance_amount') }}</dt><dd class="tw:m-0 tw:font-semibold ui-tabular-nums">{{ $money($claim->amount) }}</dd></div>
                </dl>
            </x-ui.form-section>

            @if($isEntertainment)
                <x-ui.form-section :title="__('ga.entertainment.section_event')">
                    @include('ga.claims.partials.entertainment-fields', [
                        'prefill' => $prefill,
                        'idPrefix' => 'stl-ent',
                        'valueName' => 'realization_amount',
                        'showDescriptionField' => false,
                        'relationSearchUrl' => $relationSearchUrl,
                        'today' => $today,
                    ])
                </x-ui.form-section>
            @else
                <x-ui.form-section :title="__('ga.settlement.realization')" :description="__('ga.settlement.realization_help')">
                    <x-ui.input name="realization_amount" type="text" inputmode="decimal" :label="__('ga.settlement.realization')" :value="old('realization_amount', $prefill['realization_amount'] ?? '')" x-model="realization" required data-format-number="true" data-min-threshold="1000" data-unit="IDR" class="ui-tabular-nums tw:sm:max-w-sm" />
                </x-ui.form-section>
            @endif

            <x-ui.form-section :title="__('ga.settlement.outcome')">
                <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3.5 tw:py-2.5">
                    <p role="status" aria-live="polite" class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface" x-text="outcomeMessage"></p>
                </div>

                <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:grid tw:gap-4" x-show="isRefund" x-cloak x-bind:disabled="isNotRefund">
                    <legend class="tw:mb-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.settlement.refund_section') }}</legend>
                    <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3.5 tw:text-ui-xs">
                        <span class="tw:block tw:text-on-surface-variant">{{ __('ga.settlement.refund_account') }}</span>
                        <strong class="tw:block tw:mt-0.5 tw:text-ui-sm tw:text-on-surface">{{ $refundAccount['bank_name'] ?? '-' }} &middot; <span class="ui-tabular-nums">{{ $refundAccount['account_number'] ?? '-' }}</span></strong>
                        <span class="tw:block tw:mt-0.5 tw:text-on-surface-variant">{{ $refundAccount['account_holder'] ?? '' }}</span>
                    </div>
                    <x-ui.date-picker name="refund_transfer_date" id="stl-refund-date" :label="__('ga.settlement.refund_transfer_date')" :value="old('refund_transfer_date', $prefill['refund_transfer_date'] ?? '')" :max="$today" required />
                    <x-ui.file-upload name="refund_proof" :label="__('ga.settlement.refund_proof')" :helper="__('ga.settlement.refund_proof_optional_help')" accept=".pdf,.jpg,.jpeg,.png" :allowedExtensions="['pdf', 'jpg', 'jpeg', 'png']" :maxSizeMb="10" :multiple="true" :maxFiles="(int) config('ga_claims.refund_proof_max_files', 2)" :existingFiles="$existingFiles['refund_proof'] ?? []" :required="false" />
                </fieldset>

                <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:grid tw:gap-4" x-show="isShortfall" x-cloak x-bind:disabled="isNotShortfall">
                    <legend class="tw:mb-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.settlement.shortfall_section') }}</legend>
                    <div class="tw:grid tw:content-start tw:gap-1.5">
                        <label for="stl-shortfall-bank" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.settlement.shortfall_account') }} <span class="tw:text-error" aria-hidden="true">*</span></label>
                        <select
                            id="stl-shortfall-bank"
                            name="shortfall_bank_account_id"
                            class="ui-select tw:min-h-[var(--ui-control-height-md)] @error('shortfall_bank_account_id') is-invalid @enderror"
                            required
                            @error('shortfall_bank_account_id') aria-invalid="true" aria-describedby="stl-shortfall-bank-error" @enderror
                        >
                            @foreach($bankAccounts as $bank)
                                <option value="{{ $bank->id }}" @selected($selectedBank === (string) $bank->id)>{{ $bank->bank_name }} &middot; {{ $bank->account_number }} &middot; {{ $bank->account_holder_name }}</option>
                            @endforeach
                        </select>
                        @error('shortfall_bank_account_id')
                            <p id="stl-shortfall-bank-error" class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <x-ui.textarea name="shortfall_note" :label="__('ga.settlement.shortfall_note')" :value="old('shortfall_note', $prefill['shortfall_note'] ?? '')" rows="2" maxlength="1000" />
                </fieldset>
            </x-ui.form-section>

            <x-ui.form-section :title="__('ga.settlement.receipts')" :description="__('ga.settlement.receipts_help')">
                <x-ui.file-upload name="settlement_receipt" :label="__('ga.settlement.receipts')" accept=".pdf,.jpg,.jpeg,.png,.xlsx,.xls,.doc,.docx" :allowedExtensions="['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'doc', 'docx']" :maxSizeMb="10" :multiple="true" :maxFiles="(int) config('ga_claims.settlement_receipt_max_files', 10)" :existingFiles="$existingFiles['settlement_receipt'] ?? []" :required="false" />
                <x-ui.textarea name="remarks" :label="__('ga.settlement.remarks')" :value="old('remarks', $prefill['remarks'] ?? '')" rows="2" maxlength="1000" />
            </x-ui.form-section>

            <x-ui.action-bar sticky>
                <x-slot:left>
                    <x-ui.button :href="$backUrl" variant="outline" size="md">{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                </x-slot:left>
                <x-slot:right>
                    <x-ui.button type="submit" name="intent" value="draft" variant="secondary" size="md" formnovalidate>{{ __('ga.drafts.save') }}</x-ui.button>
                    <x-ui.button type="submit" name="intent" value="submit" variant="primary" size="md" x-on:click="confirmSubmit($event)">
                        <x-slot:leading><x-ui.icon name="send" size="sm" /></x-slot:leading>
                        {{ __('ga.settlement.submit') }}
                    </x-ui.button>
                </x-slot:right>
            </x-ui.action-bar>
        </div>

        @if($isEntertainment)
            <aside class="tw:min-w-0 tw:lg:col-span-4 tw:lg:sticky tw:self-start" style="top: calc(var(--topbar-height, 56px) + 1.25rem)" aria-labelledby="stl-completeness-title">
                @include('ga.claims.partials.completeness-panel', ['panelId' => 'stl-completeness'])
            </aside>
        @endif
    </form>
</div>
@endsection
