@extends('layouts.app')
@section('title', __('finance.closure.ga_verify_title', ['number' => $claim->claim_number]))
@section('page-title', __('ga.verification.title'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('ga.detail.title', ['number' => $claim->claim_number])"
        :description="__('ga.detail.description', ['name' => $claim->employee?->name, 'department' => $claim->resolvedDepartmentName(), 'type' => \App\Models\GaClaim::claimTypeLabel($claim->claim_type)])"
        :eyebrow="__('finance.copy_review.finance_ga')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('finance.payment-vouchers.index', ['tab' => 'claims'])" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('ga.detail.back') }}</span>
            </x-ui.button>
            @if($claim->paymentVoucher)
                <x-ui.button :href="route('finance.payment-vouchers.show', $claim->paymentVoucher)" variant="outline" size="sm">
                    <x-ui.icon name="receipt" size="sm" />
                    <span>{{ $claim->paymentVoucher->voucher_number }}</span>
                </x-ui.button>
                <x-payment.branch-header-picker
                    mode="print-toolbar"
                    :selected="$claim->paymentVoucher->resolvedCompanyBranch()"
                    :print-url="route('finance.ga-claims.voucher.print', $claim)"
                    :download-url="route('finance.ga-claims.voucher.print', $claim)"
                    id-prefix="finance-claim-branch"
                />
            @endif
            @if($claim->receipt)
                <x-ui.button :href="route('ga.claims.receipt', $claim)" variant="outline" size="sm" target="_blank" rel="noopener">
                    <x-ui.icon name="printer" size="sm" />
                    <span>{{ __('common.final_copy.print_ga_receipt') }}</span>
                </x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

    @if(session('success'))
        <div class="tw:p-4 tw:rounded-lg tw:bg-success/10 tw:border tw:border-success/20 tw:text-success tw:text-ui-sm tw:flex tw:items-center tw:gap-3">
            <x-ui.icon name="check-circle" size="md" />
            <span>{{ session('success') }}</span>
        </div>
    @endif

    @if($errors->any())
        <div class="tw:p-4 tw:rounded-lg tw:bg-error/10 tw:border tw:border-error/20 tw:text-error tw:text-ui-sm tw:space-y-1">
            @foreach($errors->all() as $err)
                <div>{{ $err }}</div>
            @endforeach
        </div>
    @endif

    @if($claim->isEditedByGa())
        <x-ui.alert tone="info">
            <span class="tw:italic">
                {{ __('ga.ga_approval.edit.edited_meta', [
                    'name' => $claim->gaEditor?->name ?? 'GA',
                    'date' => $regionalFormatter->timestamp($claim->ga_edited_at),
                ]) }}
            </span>
        </x-ui.alert>
    @endif

    <div class="tw:grid tw:grid-cols-1 tw:lg:grid-cols-12 tw:gap-6">
        {{-- Left: Details & Documents --}}
        <div class="tw:min-w-0 tw:lg:col-span-8 tw:space-y-6">
            <x-ui.card :title="__('ga.labels.details_full')">
                <div class="tw:grid tw:grid-cols-2 tw:sm:grid-cols-3 tw:gap-4 tw:text-ui-xs">
                    <div>
                        <span class="tw:text-on-surface-variant tw:block">{{ __('ga.detail.number') }}:</span>
                        <strong class="ui-tabular-nums tw:text-ui-sm tw:text-on-surface">{{ $claim->claim_number }}</strong>
                    </div>
                    <div>
                        <span class="tw:text-on-surface-variant tw:block">{{ __('ga.labels.submission_date') }}:</span>
                        <strong class="tw:text-ui-sm tw:text-on-surface">{{ $regionalFormatter->date($claim->claim_date, 'human') }}</strong>
                    </div>
                    <div>
                        <span class="tw:text-on-surface-variant tw:block">{{ __('ga.labels.claim_status') }}:</span>
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                            <x-ui.status-chip :tone="\App\Support\StatusHelper::gaClaimTone($claim->status)">
                                {{ \App\Support\StatusHelper::gaClaimLabel($claim->status) }}
                            </x-ui.status-chip>
                            @if($claim->isEditedByGa())
                                <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.edited_badge') }}</x-ui.status-chip>
                            @endif
                        </div>
                    </div>
                    <div>
                        <span class="tw:text-on-surface-variant tw:block">{{ __('ga.labels.employee_payee') }}:</span>
                        <strong class="tw:text-on-surface">{{ $claim->employee?->name }}</strong>
                    </div>
                    <div>
                        <span class="tw:text-on-surface-variant tw:block">{{ __('local_invoice.labels.department') }}:</span>
                        <span>{{ $claim->resolvedDepartmentName() }}</span>
                    </div>
                    <div>
                        <span class="tw:text-on-surface-variant tw:block">{{ __('ga.labels.claim_type') }}:</span>
                        <span class="tw:inline-flex tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary">
                            {{ \App\Models\GaClaim::claimTypeLabel($claim->claim_type) }}
                        </span>
                    </div>
                    <div>
                        <span class="tw:text-on-surface-variant tw:block">{{ __('payment_voucher.fields.company_branch') }}:</span>
                        <strong class="tw:text-on-surface">{{ \App\Support\Pdf\FormDocument::branchLabel($claim->resolvedCompanyBranch()) }}</strong>
                    </div>
                    <div class="tw:col-span-full tw:border-t tw:border-outline-variant tw:pt-3">
                        <span class="tw:text-on-surface-variant tw:block">{{ __('ga.labels.claim_amount') }}:</span>
                        <span class="ui-tabular-nums tw:font-bold tw:text-ui-lg tw:text-primary">
                            Rp {{ $regionalFormatter->number(number_format($claim->amount, 0, ',', '.'), 'indonesian') }}
                        </span>
                    </div>
                    @if($claim->description)
                        <div class="tw:col-span-full tw:bg-surface-container tw:p-3 tw:rounded-sm">
                            <span class="tw:text-on-surface-variant tw:block tw:font-semibold">{{ __('common.labels_review.purpose') }}</span>
                            <span class="tw:text-on-surface">{{ $claim->description }}</span>
                        </div>
                    @endif
                    @if($claim->revision_reason)
                        <div class="tw:col-span-full tw:bg-error/10 tw:border tw:border-error/20 tw:p-3 tw:rounded-sm tw:text-error">
                            <span class="tw:block tw:font-semibold">{{ __('finance.copy_review.revision_notes') }}</span>
                            <span>{{ $claim->revision_reason }}</span>
                        </div>
                    @endif
                </div>
            </x-ui.card>

            @php
                $finShortfallClaim = $claim->advanceSettlement?->shortfallClaim;
            @endphp
            @include('ga.claims.partials.claim-extras', [
                'settleUrl' => auth()->user()->can('settle', $claim) ? route('finance.ga-claims.settlement.create', $claim) : null,
                'verifyUrl' => auth()->user()->can('verifySettlement', $claim) ? route('finance.ga-claims.settlement.verify', $claim) : null,
                'nominativePrintUrl' => $claim->paymentVoucher ? route('finance.ga-claims.voucher.print', $claim) : null,
                'shortfallShowUrl' => $finShortfallClaim ? route('finance.ga-claims.show', $finShortfallClaim) : null,
                'shortfallPrintUrl' => $finShortfallClaim?->paymentVoucher ? route('finance.ga-claims.voucher.print', $finShortfallClaim) : null,
            ])

            {{-- Dokumen Pendukung --}}
            <x-ui.card :title="__('ga.verification.supporting_private')">
                <div class="tw:space-y-3">
                    @forelse($claim->documents as $doc)
                        <div class="tw:flex tw:items-center tw:justify-between tw:p-3 tw:rounded-sm tw:border tw:border-outline-variant tw:bg-surface-container">
                            <div class="tw:flex tw:items-center tw:gap-2.5">
                                <x-ui.icon name="file-text" size="md" class="tw:text-primary" />
                                <div>
                                    <span class="tw:font-semibold tw:text-ui-xs tw:text-on-surface tw:block">{{ $doc->original_filename }}</span>
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ $doc->document_type === 'supporting' ? __('ga.claims.document_supporting') : $doc->document_type }} · {{ __('local_invoice.labels.revision') }} {{ $doc->revision_number }} · {{ number_format($doc->file_size / 1024, 1) }} KB</span>
                                </div>
                            </div>
                            <x-ui.button :href="route('ga-claim-documents.show', $doc)" target="_blank" rel="noopener" variant="outline-primary" size="sm">
                                {{ __('local_invoice.actions.download') }}
                            </x-ui.button>
                        </div>
                    @empty
                        <div class="tw:text-center tw:py-4 tw:text-ui-xs tw:text-on-surface-variant">
                            {{ __('ga.verification.empty_documents') }}
                        </div>
                    @endforelse
                </div>
            </x-ui.card>

            @if($claim->status === \App\Models\GaClaim::STATUS_NEED_REVISION)
                @can('resubmit', $claim)
                    @php
                        $finResubmitPrefill = [
                            'upd_period' => $claim->upd_period ?? $claim->claim_date?->format('Y-m') ?? \App\Support\BusinessTime::today()->format('Y-m'),
                            'upd_npk' => filled($claim->upd_npk) ? $claim->upd_npk : ($claim->employee?->npk ?? ''),
                            'upd_items' => $claim->updItems->map(static fn ($it): array => [
                                'item_date' => $it->item_date?->toDateString() ?? '',
                                'claim_description' => (string) $it->claim_description,
                                'destination' => (string) ($it->destination ?? ''),
                                'eligibility_code' => (string) ($it->eligibility_code ?: 'E'),
                                'km_over_60' => (string) ($it->km_over_60 ?? ''),
                                'km_before' => $it->km_before !== null ? (string) $it->km_before : '',
                                'km_after' => $it->km_after !== null ? (string) $it->km_after : '',
                                'km_net' => $it->km_net !== null ? (string) $it->km_net : '',
                                'amount' => (string) $it->amount,
                            ])->values()->all(),
                        ];
                        $finResubmitType = (string) old('claim_type', $claim->claim_type);
                        $finResubmitUpdItems = \App\Support\Ga\ClaimRules::initialUpdItemsForForm(old(), $finResubmitPrefill);
                        $finResubmitToday = \App\Support\BusinessTime::today()->toDateString();
                    @endphp
                    <x-ui.card :title="__('ga.detail.resubmit')">
                        <form
                            method="POST"
                            action="{{ route('finance.ga-claims.resubmit', $claim) }}"
                            enctype="multipart/form-data"
                            data-async-submit
                            class="tw:grid tw:gap-4"
                            x-data="gaClaimForm({
                                claimType: @js($finResubmitType),
                                updPeriod: @js((string) old('upd_period', $finResubmitPrefill['upd_period'])),
                                updNpk: @js((string) old('upd_npk', $finResubmitPrefill['upd_npk'])),
                                updItems: @js($finResubmitUpdItems),
                                defaultDate: @js($finResubmitToday),
                                labels: {
                                    updRowAdded: @js(__('ga.upd.row_added')),
                                    updRowRemoved: @js(__('ga.upd.row_removed')),
                                    updRemoveRow: @js(__('ga.upd.remove_row')),
                                }
                            })"
                        >
                            @csrf
                            <x-ga.claim-bank-picker :claim="$claim" id-prefix="finance-resubmit" />
                            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                                <div>
                                    <label for="finance-resubmit-claim-type" class="ui-label tw:mb-1.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                        {{ __('ga.labels.claim_type') }} <span class="tw:text-error" aria-hidden="true">*</span>
                                    </label>
                                    <select
                                        id="finance-resubmit-claim-type"
                                        name="claim_type"
                                        x-model="claimType"
                                        class="ui-select ui-select--sm @error('claim_type') is-invalid @enderror"
                                        required
                                        @error('claim_type') aria-invalid="true" aria-describedby="finance-resubmit-claim-type-error" @enderror
                                    >
                                        @foreach(($claimTypes ?? \App\Models\GaClaim::CLAIM_TYPES) as $type)
                                            <option value="{{ $type }}" @selected($finResubmitType === $type)>
                                                {{ \App\Models\GaClaim::claimTypeLabel($type) }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('claim_type')
                                        <p id="finance-resubmit-claim-type-error" class="ui-field-error" role="alert">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div x-show="!isUpd" x-bind:class="isUpd ? 'tw:hidden' : ''">
                                    <x-ui.date-picker
                                        name="claim_date"
                                        id="finance-resubmit-claim-date"
                                        :label="__('ga.form.event_date')"
                                        :value="old('claim_date', $claim->claim_date?->format('Y-m-d'))"
                                        x-bind:disabled="isUpd"
                                        required
                                    />
                                </div>
                            </div>

                            <div x-show="!isUpd">
                                <x-ui.input
                                    name="amount"
                                    id="finance-resubmit-amount"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    :label="__('ga.form.amount')"
                                    :value="old('amount', $claim->amount)"
                                    x-bind:disabled="isUpd"
                                    required
                                    data-unit="IDR"
                                    class="ui-tabular-nums"
                                />
                            </div>

                            <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0" x-show="isUpd" x-cloak x-bind:disabled="!isUpd">
                                <legend class="tw:sr-only">{{ __('ga.upd.section_title') }}</legend>
                                @include('ga.claims.partials.upd-fields', [
                                    'prefill' => $finResubmitPrefill,
                                    'idPrefix' => 'finance-resubmit-upd',
                                    'valueName' => 'amount',
                                    'showDescriptionField' => false,
                                    'today' => $finResubmitToday,
                                ])
                            </fieldset>

                            <x-ui.textarea
                                name="description"
                                id="finance-resubmit-description"
                                :label="__('ga.form.remarks')"
                                :value="old('description', $claim->description)"
                                rows="3"
                                maxlength="1000"
                            />

                            <x-ui.file-upload
                                name="supporting"
                                id="finance-resubmit-supporting"
                                :label="__('ga.self_service.replace_supporting_label')"
                                :helper="__('ga.form.support_formats')"
                                accept=".pdf,.jpg,.jpeg,.png,.xlsx,.xls,.doc,.docx"
                                :allowedExtensions="['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'doc', 'docx']"
                                :maxSizeMb="10"
                                :required="$claim->documents->isEmpty() && \App\Support\Ga\ClaimRules::requiresSupportingAttachment((string) old('claim_type', $claim->claim_type))"
                                :required-when="$claim->documents->isEmpty() ? '!isSupportingOptional' : null"
                            />

                            <div class="tw:flex tw:justify-end">
                                <x-ui.button type="submit" variant="primary" size="sm">
                                    <x-slot:leading><x-ui.icon name="send" size="sm" /></x-slot:leading>
                                    {{ __('ga.detail.resubmit') }}
                                </x-ui.button>
                            </div>
                        </form>
                    </x-ui.card>
                @endcan
            @endif
        </div>

        {{-- Right: Destination Bank & Finance Verification --}}
        <div class="tw:min-w-0 tw:lg:col-span-4 tw:space-y-6">
            {{-- Destination Bank --}}
            @php $claimBank = $claim->resolvedBankDetails(); @endphp
            <x-ui.card :title="__('ga.verification.bank_destination')">
                <div class="tw:space-y-2 tw:text-ui-xs">
                    <div class="tw:flex tw:justify-between">
                        <span class="tw:text-on-surface-variant">{{ __('common.labels_review.bank_label') }}</span>
                        <strong class="tw:text-on-surface">{{ $claimBank['bank_name'] }}</strong>
                    </div>
                    <div class="tw:flex tw:justify-between">
                        <span class="tw:text-on-surface-variant">{{ __('ga.detail.bank_number') }}:</span>
                        <strong class="ui-tabular-nums tw:text-on-surface">{{ $claimBank['account_number'] }}</strong>
                    </div>
                    <div class="tw:flex tw:justify-between">
                        <span class="tw:text-on-surface-variant">{{ __('local_invoice.labels.account_name') }}:</span>
                        <strong class="tw:text-on-surface">{{ $claimBank['account_holder_name'] }}</strong>
                    </div>
                    @if(! empty($claimBank['label']))
                        <div class="tw:flex tw:justify-between">
                            <span class="tw:text-on-surface-variant">{{ __('ga.bank_accounts.label_short') }}:</span>
                            <strong class="tw:text-on-surface">{{ $claimBank['label'] }}</strong>
                        </div>
                    @endif
                    <div class="tw:pt-2 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('ga.form.bank_snapshot') }}
                    </div>
                </div>
                @if($claim->isReadyToPay() && $claim->approved_bank_snapshot === null && $claim->approved_bank_hash === null)
                    @can('reverifyBank', $claim)
                        <form method="POST" action="{{ route('finance.ga-claims.reverify-bank', $claim) }}" class="tw:mt-4">
                            @csrf
                            <p class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance_controls.reverify_bank_help') }}</p>
                            <x-ui.button type="submit" size="sm">{{ __('finance_controls.reverify_bank') }}</x-ui.button>
                        </form>
                    @endcan
                @endif
            </x-ui.card>

            {{-- Verification Action --}}
            <x-ui.card :title="__('ga.verification.actions')">
                @if($claim->isAdvanceShortfall() && in_array($claim->status, [\App\Models\GaClaim::STATUS_SUBMITTED, \App\Models\GaClaim::STATUS_BASIC_VERIFIED], true))
                    <x-ui.alert tone="info">
                        <div class="tw:grid tw:gap-2">
                            <span>{{ __('ga.settlement.shortfall_parent_notice', ['number' => $claim->advanceClaim?->claim_number ?? '-']) }}</span>
                            @if($claim->advanceClaim)
                                <div>
                                    <x-ui.button :href="route('finance.ga-claims.show', $claim->advanceClaim)" variant="outline-primary" size="sm">
                                        <x-slot:leading><x-ui.icon name="external-link" size="sm" /></x-slot:leading>
                                        {{ __('ga.settlement.open_parent_advance') }} ({{ $claim->advanceClaim->claim_number }})
                                    </x-ui.button>
                                </div>
                            @endif
                        </div>
                    </x-ui.alert>
                @elseif(in_array($claim->status, [\App\Models\GaClaim::STATUS_SUBMITTED, \App\Models\GaClaim::STATUS_BASIC_VERIFIED], true))
                    <div class="tw:space-y-4">
                        <p class="tw:text-ui-xs tw:text-on-surface-variant">
                            {{ __('ga.verification.help') }}
                        </p>

                        {{-- Approve Button Form --}}
                        <form method="POST" action="{{ route('finance.ga-claims.verify', $claim) }}" onsubmit="event.preventDefault(); window.AdasiAlert.confirm({title: {{ json_encode(__('ga.verification.approve_title'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, text: {{ json_encode(__('ga.verification.approve_confirm'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, confirmText: {{ json_encode(__('ga.verification.approve_yes'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, cancelText: {{ json_encode(__('local_invoice.actions.cancel'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}}).then(r => { if (r.isConfirmed) { window.AdasiButton?.submitForm ? window.AdasiButton.submitForm(this) : this.submit(); } });">
                            @csrf
                            <input type="hidden" name="approve" value="1">
                            <x-ui.button type="submit" variant="primary" size="sm" class="tw:w-full">
                                <x-ui.icon name="check-circle" size="sm" />
                                <span>{{ __('ga.verification.approve') }}</span>
                            </x-ui.button>
                        </form>

                        <hr class="tw:border-outline-variant tw:my-2">

                        {{-- Request Revision Form --}}
                        <div x-data="{ revisionOpen: @js($errors->any()) }">
                            <x-ui.button
                                type="button"
                                variant="danger-outline"
                                size="sm"
                                class="tw:w-full"
                                x-on:click="revisionOpen = !revisionOpen"
                                x-bind:aria-expanded="revisionOpen.toString()"
                                aria-expanded="{{ $errors->any() ? 'true' : 'false' }}"
                                aria-controls="revisionCollapse"
                            >
                                <x-ui.icon name="alert-circle" size="sm" />
                                <span>{{ __('ga.verification.request_revision') }}</span>
                            </x-ui.button>

                            <div class="tw:mt-3" id="revisionCollapse" x-show="revisionOpen" @unless($errors->any()) x-cloak @endunless>
                                <form method="POST" action="{{ route('finance.ga-claims.verify', $claim) }}" class="tw:space-y-2">
                                    @csrf
                                    <input type="hidden" name="approve" value="0">
                                    <label for="finance-revision-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.labels.revision_required') }} <span class="tw:text-error" aria-hidden="true">*</span></label>
                                    <textarea
                                        id="finance-revision-reason"
                                        name="reason"
                                        rows="3"
                                        maxlength="1000"
                                        class="ui-textarea @error('reason') is-invalid @enderror"
                                        required
                                        placeholder="{{ __('ga.verification.reason_example') }}"
                                        @error('reason') aria-invalid="true" aria-describedby="finance-revision-reason-error" @enderror
                                    >{{ old('reason') }}</textarea>
                                    @error('reason')
                                        <p id="finance-revision-reason-error" class="ui-field-error" role="alert">{{ $message }}</p>
                                    @enderror
                                    <x-ui.button type="submit" variant="danger" size="sm" class="tw:w-full">
                                        {{ __('ga.verification.send_revision') }}
                                    </x-ui.button>
                                </form>
                            </div>
                        </div>
                    </div>
                @elseif(in_array($claim->status, [\App\Models\GaClaim::STATUS_PENDING_DEPT_HEAD, \App\Models\GaClaim::STATUS_PENDING_GA], true))
                    @php
                        $finEscalated = $claim->requiresDeptHeadEscalation($claim->department);
                        $finHeadName = $claim->department?->head?->name ?? $claim->department?->head?->user?->name ?? '-';
                    @endphp
                    @if($claim->isPendingGa())
                    <div class="tw:p-3 tw:rounded-sm tw:bg-warning/10 tw:border tw:border-warning/25 tw:text-on-surface tw:text-ui-xs tw:grid tw:gap-2">
                        <strong>{{ __('ga.ga_approval.banners.pending_title') }}</strong>
                        <p class="tw:m-0">{{ __('ga.ga_approval.banners.finance_locked_body') }}</p>
                        @can('decideAsGa', $claim)
                            <div class="tw:pt-1">
                                <x-ui.button :href="route('ga.approvals.show', $claim)" variant="primary" size="sm" class="tw:w-full">
                                    <x-slot:leading><x-ui.icon name="clipboard-check" size="sm" /></x-slot:leading>
                                    {{ __('ga.ga_approval.actions.open_approval_page') }}
                                </x-ui.button>
                            </div>
                        @endcan
                    </div>
                    @else
                    <div class="tw:p-3 tw:rounded-sm {{ $finEscalated ? 'tw:bg-primary/10 tw:border tw:border-primary/20 tw:text-on-surface' : 'tw:bg-warning/10 tw:border tw:border-warning/25 tw:text-on-surface' }} tw:text-ui-xs tw:grid tw:gap-2">
                        <strong>{{ __($finEscalated ? 'ga.dept_head.banners.escalated_title' : 'ga.dept_head.banners.pending_title') }}</strong>
                        <p class="tw:m-0">
                            {{ $finEscalated
                                ? __('ga.dept_head.banners.escalated_body', ['department' => $claim->resolvedDepartmentName() ?? '-'])
                                : __('ga.dept_head.banners.pending_target', ['department' => $claim->resolvedDepartmentName() ?? '-', 'head' => $finHeadName]) }}
                        </p>
                        @can('decideAsDeptHead', $claim)
                            <div class="tw:pt-1 tw:grid tw:gap-2">
                                <x-ui.button type="button" variant="primary" size="sm" class="tw:w-full" data-ui-modal-open="#deptHeadApproveModal">
                                    <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                                    {{ __('ga.dept_head.actions.approve') }}
                                </x-ui.button>
                                <x-ui.button type="button" variant="danger-outline" size="sm" class="tw:w-full" data-ui-modal-open="#deptHeadRejectModal">
                                    <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                                    {{ __('ga.dept_head.actions.reject') }}
                                </x-ui.button>
                                <x-ui.button :href="route('dept-head.approvals.show', $claim)" variant="outline" size="sm" class="tw:w-full">
                                    <x-slot:leading><x-ui.icon name="user-check" size="sm" /></x-slot:leading>
                                    {{ __('ga.dept_head.actions.open_approval_page') }}
                                </x-ui.button>
                            </div>
                        @endcan
                    </div>
                    @endif
                    @can('cancelReadyToPay', $claim)
                        <section class="tw:mt-4 tw:pt-4 tw:border-t tw:border-outline-variant" aria-labelledby="ga-cancel-title">
                            <h3 id="ga-cancel-title" class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.cancel.title') }}</h3>
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.cancel.description') }}</p>
                            <form method="POST" action="{{ route('finance.ga-claims.cancel', $claim) }}" class="tw:mt-3 tw:space-y-2"
                                onsubmit="event.preventDefault(); if (!this.reportValidity()) { return; } window.AdasiAlert.confirm({title: {{ json_encode(__('ga.cancel.title'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, text: {{ json_encode(__('ga.cancel.confirm', ['number' => $claim->claim_number, 'voucher' => $claim->paymentVoucher?->voucher_number ?? '-']), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, confirmText: {{ json_encode(__('ga.cancel.submit'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, cancelText: {{ json_encode(__('local_invoice.actions.cancel'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}}).then(r => { if (r.isConfirmed) { window.AdasiButton?.submitForm ? window.AdasiButton.submitForm(this) : this.submit(); } });">
                                @csrf
                                <label for="finance-cancel-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.cancel.reason') }} <span class="tw:text-error" aria-hidden="true">*</span></label>
                                <textarea
                                    id="finance-cancel-reason"
                                    name="reason"
                                    rows="3"
                                    maxlength="1000"
                                    required
                                    class="ui-textarea @error('reason', 'cancelClaim') is-invalid @enderror"
                                    aria-describedby="finance-cancel-reason-help @error('reason', 'cancelClaim') finance-cancel-reason-error @enderror"
                                    @error('reason', 'cancelClaim') aria-invalid="true" @enderror
                                >{{ $errors->cancelClaim->any() ? old('reason') : '' }}</textarea>
                                <p id="finance-cancel-reason-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.cancel.reason_help') }}</p>
                                @error('reason', 'cancelClaim')
                                    <p id="finance-cancel-reason-error" class="ui-field-error" role="alert">{{ $message }}</p>
                                @enderror
                                <x-ui.button type="submit" variant="danger-outline" size="sm" class="tw:w-full">
                                    <x-ui.icon name="ban" size="sm" />
                                    <span>{{ __('ga.cancel.submit') }}</span>
                                </x-ui.button>
                            </form>
                        </section>
                    @endcan
                @elseif($claim->status === \App\Models\GaClaim::STATUS_READY_TO_PAY)
                    <div class="tw:p-3 tw:rounded-sm tw:bg-success/10 tw:border tw:border-success/20 tw:text-success tw:text-ui-xs">
                        <strong>{{ __('local_invoice.labels.ready_to_pay') }}</strong>
                        <p class="tw:m-0 tw:mt-1">{{ __('ga.verification.ready_help') }}</p>
                    </div>
                    @can('cancelReadyToPay', $claim)
                        <section class="tw:mt-4 tw:pt-4 tw:border-t tw:border-outline-variant" aria-labelledby="ga-cancel-title">
                            <h3 id="ga-cancel-title" class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.cancel.title') }}</h3>
                            @if($isReservedInActiveBatch)
                                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.cancel.reserved_hint') }}</p>
                            @else
                                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.cancel.description') }}</p>
                                <form method="POST" action="{{ route('finance.ga-claims.cancel', $claim) }}" class="tw:mt-3 tw:space-y-2"
                                    onsubmit="event.preventDefault(); if (!this.reportValidity()) { return; } window.AdasiAlert.confirm({title: {{ json_encode(__('ga.cancel.title'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, text: {{ json_encode(__('ga.cancel.confirm', ['number' => $claim->claim_number, 'voucher' => $claim->paymentVoucher?->voucher_number ?? '-']), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, confirmText: {{ json_encode(__('ga.cancel.submit'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}, cancelText: {{ json_encode(__('local_invoice.actions.cancel'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}}).then(r => { if (r.isConfirmed) { window.AdasiButton?.submitForm ? window.AdasiButton.submitForm(this) : this.submit(); } });">
                                    @csrf
                                    <label for="finance-cancel-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.cancel.reason') }} <span class="tw:text-error" aria-hidden="true">*</span></label>
                                    <textarea
                                        id="finance-cancel-reason"
                                        name="reason"
                                        rows="3"
                                        maxlength="1000"
                                        required
                                        class="ui-textarea @error('reason', 'cancelClaim') is-invalid @enderror"
                                        aria-describedby="finance-cancel-reason-help @error('reason', 'cancelClaim') finance-cancel-reason-error @enderror"
                                        @error('reason', 'cancelClaim') aria-invalid="true" @enderror
                                    >{{ $errors->cancelClaim->any() ? old('reason') : '' }}</textarea>
                                    <p id="finance-cancel-reason-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.cancel.reason_help') }}</p>
                                    @error('reason', 'cancelClaim')
                                        <p id="finance-cancel-reason-error" class="ui-field-error" role="alert">{{ $message }}</p>
                                    @enderror
                                    <x-ui.button type="submit" variant="danger-outline" size="sm" class="tw:w-full">
                                        <x-ui.icon name="ban" size="sm" />
                                        <span>{{ __('ga.cancel.submit') }}</span>
                                    </x-ui.button>
                                </form>
                            @endif
                        </section>
                    @endcan
                @elseif($claim->status === \App\Models\GaClaim::STATUS_PAID)
                    <div class="tw:p-3 tw:rounded-sm tw:bg-primary/10 tw:border tw:border-primary/20 tw:text-primary tw:text-ui-xs">
                        <strong>{{ __('ga.verification.paid') }}</strong>
                        <p class="tw:m-0 tw:mt-1">{{ __('ga.verification.paid_help') }}</p>
                    </div>
                @elseif($claim->status === \App\Models\GaClaim::STATUS_NEED_REVISION)
                    <div class="tw:p-3 tw:rounded-sm tw:bg-error/10 tw:border tw:border-error/20 tw:text-error tw:text-ui-xs">
                        <strong>{{ __('ga.verification.await_revision') }}</strong>
                        <p class="tw:m-0 tw:mt-1">{{ __('ga.verification.revision_help') }}</p>
                    </div>
                @endif
            </x-ui.card>

            {{-- Timeline --}}
            <x-ui.card :title="__('local_invoice.labels.status_history')">
                <div class="tw:space-y-3 tw:text-ui-xs">
                    @forelse($claim->statusHistories as $hist)
                        <div class="tw:p-2 tw:rounded-sm tw:bg-surface-container">
                            <div class="tw:flex tw:justify-between">
                                <strong>{{ \App\Models\GaClaim::eventLabel($hist->event) }}</strong>
                                <span class="tw:text-on-surface-variant">{{ $regionalFormatter->timestamp($hist->created_at, 'short_datetime') }}</span>
                            </div>
                            <div class="tw:text-on-surface-variant">{{ __('ga.detail.actor', ['name' => $hist->actor?->name ?? __('ga.detail.system')]) }}</div>
                            @if($hist->notes)
                                <div class="tw:mt-1 tw:text-ui-xs tw:italic">{{ $hist->notes }}</div>
                            @endif
                        </div>
                    @empty
                        <div class="tw:text-on-surface-variant">{{ __('local_invoice.empty.activity') }}</div>
                    @endforelse
                </div>
            </x-ui.card>
        </div>
    </div>
</div>

@if($claim->isPendingDeptHead() && auth()->user()?->can('decideAsDeptHead', $claim))
    @include('dept-head.approvals._decision-modals', [
        'claim' => $claim,
        'returnTo' => 'finance_ga_claim',
    ])
@endif
@endsection
