@extends('layouts.app')
@section('title', __('finance.closure.ga_verify_title', ['number' => $claim->claim_number]))
@section('page-title', __('ga.verification.title'))

@php
    use App\Models\GaClaim;

    $claim->loadMissing([
        'updItems',
        'entertainmentDetails.relations',
        'advanceClaim.entertainmentDetails.relations',
        'advanceSettlement.shortfallClaim.paymentVoucher',
    ]);
    $claimBank = $claim->resolvedBankDetails();
    $finShortfallClaim = $claim->advanceSettlement?->shortfallClaim;

    $entertainmentCount = $claim->resolvedEntertainmentDetails()->count();
    $hasLines = $claim->isUpd() || $claim->updItems->isNotEmpty() || $claim->isEntertainmentSales() || $entertainmentCount > 0;
    $hasSettlement = $claim->isAdvanceRequest() || ($claim->isAdvanceShortfall() && $claim->advanceClaim !== null);
    $canResubmit = $claim->status === GaClaim::STATUS_NEED_REVISION && auth()->user()?->can('resubmit', $claim);

    $topTabs = [
        ['id' => 'ga-claim-record', 'label' => __('ga.record.tab_claim')],
        ['id' => 'ga-claim-verification', 'label' => __('finance.record.tab_verification')],
    ];
    if ($canResubmit) {
        $topTabs[] = ['id' => 'ga-claim-resubmit', 'label' => __('ga.record.tab_resubmit')];
    }
    $topActive = match (true) {
        $errors->cancelClaim->any() || $errors->has('reason') => 'ga-claim-verification',
        $errors->any() && $canResubmit => 'ga-claim-resubmit',
        default => 'ga-claim-record',
    };

    $bottomTabs = [];
    if ($hasLines) {
        $bottomTabs[] = ['id' => 'ga-claim-lines', 'label' => __('ga.record.tab_lines'), 'count' => $claim->updItems->count() ?: $entertainmentCount];
    }
    if ($hasSettlement) {
        $bottomTabs[] = ['id' => 'ga-claim-settlement', 'label' => __('ga.record.tab_settlement')];
    }
    $bottomTabs[] = ['id' => 'ga-claim-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $claim->documents->count()];
    $bottomTabs[] = ['id' => 'ga-claim-timeline', 'label' => __('common.record_workspace.tab_timeline'), 'count' => $claim->statusHistories->count()];
    $bottomActive = $errors->settlementVerify->any() && $hasSettlement ? 'ga-claim-settlement' : $bottomTabs[0]['id'];

    $documentGrid = $claim->documents->isEmpty()
        ? null
        : \App\Support\Grid\MmtSatelliteLocalGrids::gaClaimDocuments($claim->documents, $regionalFormatter);
    $extrasUrls = [
        'claim' => $claim,
        'settleUrl' => auth()->user()->can('settle', $claim) ? route('finance.ga-claims.settlement.create', $claim) : null,
        'verifyUrl' => auth()->user()->can('verifySettlement', $claim) ? route('finance.ga-claims.settlement.verify', $claim) : null,
        'nominativePrintUrl' => $claim->paymentVoucher ? route('finance.ga-claims.voucher.print', $claim) : null,
        'shortfallShowUrl' => $finShortfallClaim ? route('finance.ga-claims.show', $finShortfallClaim) : null,
        'shortfallPrintUrl' => $finShortfallClaim?->paymentVoucher ? route('finance.ga-claims.voucher.print', $finShortfallClaim) : null,
    ];
@endphp

@section('content')
<x-ui.record-workspace
    id="ga-claim-ws"
    storage-key="finance.ga-claim"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="__('ga.detail.title', ['number' => $claim->claim_number])"
            :description="__('ga.detail.description', ['name' => $claim->employee?->name, 'department' => $claim->resolvedDepartmentName(), 'type' => GaClaim::claimTypeLabel($claim->claim_type)])"
            :record-nav="$recordNav ?? null"
            menu-id="finance-ga-claim-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::gaClaimTone($claim->status)" size="md">
                    {{ \App\Support\StatusHelper::gaClaimLabel($claim->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route('finance.payment-vouchers.index', ['tab' => 'claims'])" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('ga.detail.back') }}</span>
                </x-ui.button>
            </x-slot:actions>
            @if($claim->paymentVoucher || $claim->receipt || $claim->advanceClaim || $finShortfallClaim)
                <x-slot:references>
                    @if($claim->paymentVoucher)
                        <x-ui.grid-command-item :href="route('finance.payment-vouchers.show', $claim->paymentVoucher)" icon="receipt">
                            {{ $claim->paymentVoucher->voucher_number }}
                        </x-ui.grid-command-item>
                    @endif
                    @if($claim->receipt)
                        <x-ui.grid-command-item :href="route('ga.claims.receipt', $claim)" icon="printer">
                            {{ __('common.final_copy.print_ga_receipt') }}
                        </x-ui.grid-command-item>
                    @endif
                    @if($claim->advanceClaim)
                        <x-ui.grid-command-item :href="route('finance.ga-claims.show', $claim->advanceClaim)" icon="external-link">
                            {{ __('ga.settlement.open_parent_advance') }} ({{ $claim->advanceClaim->claim_number }})
                        </x-ui.grid-command-item>
                    @endif
                    @if($finShortfallClaim)
                        <x-ui.grid-command-item :href="route('finance.ga-claims.show', $finShortfallClaim)" icon="external-link">
                            {{ $finShortfallClaim->claim_number }}
                        </x-ui.grid-command-item>
                    @endif
                </x-slot:references>
            @endif
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: the claim record (General | Control | Bank). --}}
    <x-ui.record-pane id="ga-claim-record" :active="$topActive === 'ga-claim-record'">
        @if(session('success'))
            <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
        @endif
        @if($errors->any() && $topActive === 'ga-claim-record')
            <x-ui.alert tone="error">
                @foreach($errors->all() as $err)
                    <div>{{ $err }}</div>
                @endforeach
            </x-ui.alert>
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

        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('ga.detail.number')" :value="$claim->claim_number" :numeric="true" />
                <x-ui.record-field :label="__('ga.labels.submission_date')" :value="$regionalFormatter->date($claim->claim_date, 'human')" />
                <x-ui.record-field :label="__('ga.labels.employee_payee')" :value="$claim->employee?->name" />
                <x-ui.record-field :label="__('local_invoice.labels.department')" :value="$claim->resolvedDepartmentName()" />
                <x-ui.record-field :label="__('ga.labels.claim_type')" :value="GaClaim::claimTypeLabel($claim->claim_type)" />
                <x-ui.record-field :label="__('payment_voucher.fields.company_branch')" :value="\App\Support\Pdf\FormDocument::branchLabel($claim->resolvedCompanyBranch())" />
            </x-ui.record-fields>

            <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-2">
            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('ga.labels.claim_status')">
                    <span class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1.5">
                        <x-ui.status-chip :tone="\App\Support\StatusHelper::gaClaimTone($claim->status)">
                            {{ \App\Support\StatusHelper::gaClaimLabel($claim->status) }}
                        </x-ui.status-chip>
                        @if($claim->isEditedByGa())
                            <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.edited_badge') }}</x-ui.status-chip>
                        @endif
                    </span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('ga.labels.claim_amount')" :numeric="true">
                    <strong class="tw:text-primary">Rp {{ $regionalFormatter->number(number_format($claim->amount, 0, ',', '.'), 'indonesian') }}</strong>
                </x-ui.record-field>
                @if($claim->description)
                    <x-ui.record-field :label="__('common.labels_review.purpose')" :value="$claim->description" :wide="true" />
                @endif
                @if($claim->revision_reason)
                    <x-ui.record-field :label="__('finance.copy_review.revision_notes')" :wide="true">
                        <span class="tw:text-error">{{ $claim->revision_reason }}</span>
                    </x-ui.record-field>
                @endif
                @if($claim->paymentVoucher)
                    <x-ui.record-field :label="__('payment_voucher.labels.voucher_number')" :value="$claim->paymentVoucher->voucher_number" :numeric="true" />
                @endif
            </x-ui.record-fields>

                    @if($claim->paymentVoucher)
                        <x-payment.branch-header-picker
                            mode="print-toolbar"
                            :selected="$claim->paymentVoucher->resolvedCompanyBranch()"
                            :print-url="route('finance.ga-claims.voucher.print', $claim)"
                            :download-url="route('finance.ga-claims.voucher.print', $claim)"
                            id-prefix="finance-claim-branch"
                        />
                    @endif
            </div>

            <div class="tw:min-w-0">
                <x-ui.record-fields :title="__('ga.record.group_bank')">
                    <x-ui.record-field :label="__('common.labels_review.bank_label')" :value="$claimBank['bank_name']" />
                    <x-ui.record-field :label="__('ga.detail.bank_number')" :value="$claimBank['account_number']" :numeric="true" />
                    <x-ui.record-field :label="__('local_invoice.labels.account_name')" :value="$claimBank['account_holder_name']" />
                    @if(! empty($claimBank['label']))
                        <x-ui.record-field :label="__('ga.bank_accounts.label_short')" :value="$claimBank['label']" />
                    @endif
                </x-ui.record-fields>
                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.form.bank_snapshot') }}</p>
                @if($claim->isReadyToPay() && $claim->approved_bank_snapshot === null && $claim->approved_bank_hash === null)
                    @can('reverifyBank', $claim)
                        <form method="POST" action="{{ route('finance.ga-claims.reverify-bank', $claim) }}" class="tw:mt-3">
                            @csrf
                            <p class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance_controls.reverify_bank_help') }}</p>
                            <x-ui.button type="submit" size="sm">{{ __('finance_controls.reverify_bank') }}</x-ui.button>
                        </form>
                    @endcan
                @endif
            </div>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: Finance verification, revision request and cancellation. --}}
    <x-ui.record-pane id="ga-claim-verification" :active="$topActive === 'ga-claim-verification'">
        @if($topActive === 'ga-claim-verification' && ($errors->any() || $errors->cancelClaim->any()))
            <x-ui.alert tone="error">
                @foreach($errors->all() as $err)
                    <div>{{ $err }}</div>
                @endforeach
                @foreach($errors->cancelClaim->all() as $err)
                    <div>{{ $err }}</div>
                @endforeach
            </x-ui.alert>
        @endif

        <div class="tw:grid tw:gap-4 tw:max-w-2xl">
            <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('ga.verification.actions') }}</h2>

            @if($claim->isAdvanceShortfall() && in_array($claim->status, [GaClaim::STATUS_SUBMITTED, GaClaim::STATUS_BASIC_VERIFIED], true))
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
            @elseif(in_array($claim->status, [GaClaim::STATUS_SUBMITTED, GaClaim::STATUS_BASIC_VERIFIED], true))
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.verification.help') }}</p>

                <div x-data="adasiRevisionToggle" data-alpine-config="{{ json_encode(['open' => $errors->any()], JSON_UNESCAPED_UNICODE) }}" class="tw:grid tw:gap-3">
                    <div class="tw:flex tw:flex-wrap tw:gap-2">
                        <form method="POST" action="{{ route('finance.ga-claims.verify', $claim) }}"
                            data-adasi-confirm-submit="confirm"
                            data-confirm-use-button-submit="true"
                            data-confirm-title="{{ __('ga.verification.approve_title') }}"
                            data-confirm-text="{{ __('ga.verification.approve_confirm') }}"
                            data-confirm-ok="{{ __('ga.verification.approve_yes') }}"
                            data-confirm-cancel="{{ __('local_invoice.actions.cancel') }}">
                            @csrf
                            <input type="hidden" name="approve" value="1">
                            <x-ui.button type="submit" variant="primary" size="sm">
                                <x-ui.icon name="check-circle" size="sm" />
                                <span>{{ __('ga.verification.approve') }}</span>
                            </x-ui.button>
                        </form>

                        <x-ui.button
                            type="button"
                            variant="danger-outline"
                            size="sm"
                            x-on:click="toggle()"
                            x-bind:aria-expanded="expandedAttr"
                            aria-expanded="{{ $errors->any() ? 'true' : 'false' }}"
                            aria-controls="revisionCollapse"
                        >
                            <x-ui.icon name="alert-circle" size="sm" />
                            <span>{{ __('ga.verification.request_revision') }}</span>
                        </x-ui.button>
                    </div>

                    <div id="revisionCollapse" x-show="open" @unless($errors->any()) x-cloak @endunless>
                        <form method="POST" action="{{ route('finance.ga-claims.verify', $claim) }}" class="tw:space-y-2">
                            @csrf
                            <input type="hidden" name="approve" value="0">
                            <label for="finance-revision-reason" class="ui-label tw:mb-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.labels.revision_required') }} <span class="tw:text-error" aria-hidden="true">*</span></label>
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
                            <x-ui.button type="submit" variant="danger" size="sm">
                                {{ __('ga.verification.send_revision') }}
                            </x-ui.button>
                        </form>
                    </div>
                </div>
            @elseif(in_array($claim->status, [GaClaim::STATUS_PENDING_DEPT_HEAD, GaClaim::STATUS_PENDING_GA], true))
                @php
                    $finEscalated = $claim->requiresDeptHeadEscalation($claim->department);
                    $finHeadName = $claim->department?->head?->name ?? $claim->department?->head?->user?->name ?? '-';
                @endphp
                @if($claim->isPendingGa())
                    <div class="tw:p-3 tw:rounded-ui-sm tw:bg-warning-container tw:border tw:border-warning tw:text-on-warning-container tw:text-ui-xs tw:grid tw:gap-2">
                        <strong>{{ __('ga.ga_approval.banners.pending_title') }}</strong>
                        <p class="tw:m-0">{{ __('ga.ga_approval.banners.finance_locked_body') }}</p>
                        @can('decideAsGa', $claim)
                            <div class="tw:pt-1">
                                <x-ui.button :href="route('ga.approvals.show', $claim)" variant="primary" size="sm">
                                    <x-slot:leading><x-ui.icon name="clipboard-check" size="sm" /></x-slot:leading>
                                    {{ __('ga.ga_approval.actions.open_approval_page') }}
                                </x-ui.button>
                            </div>
                        @endcan
                    </div>
                @else
                    <div class="tw:p-3 tw:rounded-ui-sm {{ $finEscalated ? 'tw:bg-primary-container tw:border tw:border-primary tw:text-on-primary-container' : 'tw:bg-warning-container tw:border tw:border-warning tw:text-on-warning-container' }} tw:text-ui-xs tw:grid tw:gap-2">
                        <strong>{{ __($finEscalated ? 'ga.dept_head.banners.escalated_title' : 'ga.dept_head.banners.pending_title') }}</strong>
                        <p class="tw:m-0">
                            {{ $finEscalated
                                ? __('ga.dept_head.banners.escalated_body', ['department' => $claim->resolvedDepartmentName() ?? '-'])
                                : __('ga.dept_head.banners.pending_target', ['department' => $claim->resolvedDepartmentName() ?? '-', 'head' => $finHeadName]) }}
                        </p>
                        @can('decideAsDeptHead', $claim)
                            <div class="tw:pt-1 tw:flex tw:flex-wrap tw:gap-2">
                                <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#deptHeadApproveModal">
                                    <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                                    {{ __('ga.dept_head.actions.approve') }}
                                </x-ui.button>
                                <x-ui.button type="button" variant="danger-outline" size="sm" data-ui-modal-open="#deptHeadRejectModal">
                                    <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                                    {{ __('ga.dept_head.actions.reject') }}
                                </x-ui.button>
                                <x-ui.button :href="route('dept-head.approvals.show', $claim)" variant="outline" size="sm">
                                    <x-slot:leading><x-ui.icon name="user-check" size="sm" /></x-slot:leading>
                                    {{ __('ga.dept_head.actions.open_approval_page') }}
                                </x-ui.button>
                            </div>
                        @endcan
                    </div>
                @endif
            @elseif($claim->status === GaClaim::STATUS_READY_TO_PAY)
                <div class="tw:p-3 tw:rounded-ui-sm tw:bg-success-container tw:border tw:border-success tw:text-on-success-container tw:text-ui-xs">
                    <strong>{{ __('local_invoice.labels.ready_to_pay') }}</strong>
                    <p class="tw:m-0 tw:mt-1">{{ __('ga.verification.ready_help') }}</p>
                </div>
            @elseif($claim->status === GaClaim::STATUS_PAID)
                <div class="tw:p-3 tw:rounded-ui-sm tw:bg-primary-container tw:border tw:border-primary tw:text-on-primary-container tw:text-ui-xs">
                    <strong>{{ __('ga.verification.paid') }}</strong>
                    <p class="tw:m-0 tw:mt-1">{{ __('ga.verification.paid_help') }}</p>
                </div>
            @elseif($claim->status === GaClaim::STATUS_NEED_REVISION)
                <div class="tw:p-3 tw:rounded-ui-sm tw:bg-error-container tw:border tw:border-error tw:text-on-error-container tw:text-ui-xs">
                    <strong>{{ __('ga.verification.await_revision') }}</strong>
                    <p class="tw:m-0 tw:mt-1">{{ __('ga.verification.revision_help') }}</p>
                </div>
            @endif

            @if(in_array($claim->status, [GaClaim::STATUS_PENDING_DEPT_HEAD, GaClaim::STATUS_PENDING_GA, GaClaim::STATUS_READY_TO_PAY], true))
                @can('cancelReadyToPay', $claim)
                    <section class="tw:mt-2 tw:pt-4 tw:border-t tw:border-outline-variant" aria-labelledby="ga-cancel-title">
                        <h3 id="ga-cancel-title" class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.cancel.title') }}</h3>
                        @if($claim->status === GaClaim::STATUS_READY_TO_PAY && $isReservedInActiveBatch)
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.cancel.reserved_hint') }}</p>
                        @else
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.cancel.description') }}</p>
                            <form method="POST" action="{{ route('finance.ga-claims.cancel', $claim) }}" class="tw:mt-3 tw:space-y-2"
                                data-adasi-confirm-submit="confirm"
                                data-confirm-validate="true"
                                data-confirm-use-button-submit="true"
                                data-confirm-title="{{ __('ga.cancel.title') }}"
                                data-confirm-text="{{ __('ga.cancel.confirm', ['number' => $claim->claim_number, 'voucher' => $claim->paymentVoucher?->voucher_number ?? '-']) }}"
                                data-confirm-ok="{{ __('ga.cancel.submit') }}"
                                data-confirm-cancel="{{ __('local_invoice.actions.cancel') }}">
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
                                <x-ui.button type="submit" variant="danger-outline" size="sm">
                                    <x-ui.icon name="ban" size="sm" />
                                    <span>{{ __('ga.cancel.submit') }}</span>
                                </x-ui.button>
                            </form>
                        @endif
                    </section>
                @endcan
            @endif
        </div>
    </x-ui.record-pane>

    @if($canResubmit)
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
        <x-ui.record-pane id="ga-claim-resubmit" :active="$topActive === 'ga-claim-resubmit'">
            <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('ga.detail.resubmit') }}</h2>
            @php
                $finResubmitFormConfig = [
                    'claimType' => $finResubmitType,
                    'updPeriod' => (string) old('upd_period', $finResubmitPrefill['upd_period']),
                    'updNpk' => (string) old('upd_npk', $finResubmitPrefill['upd_npk']),
                    'updItems' => $finResubmitUpdItems,
                    'defaultDate' => $finResubmitToday,
                    'labels' => [
                        'updLineCount' => __('ga.upd.line_count', ['count' => ':count']),
                        'updRowHeading' => __('ga.upd.row_heading', ['index' => ':index']),
                        'updRowAdded' => __('ga.upd.row_added'),
                        'updRowRemoved' => __('ga.upd.row_removed'),
                        'updRemoveRow' => __('ga.upd.remove_row'),
                    ],
                ];
            @endphp
            <form
                method="POST"
                action="{{ route('finance.ga-claims.resubmit', $claim) }}"
                enctype="multipart/form-data"
                data-async-submit
                class="tw:grid tw:gap-4 tw:max-w-4xl"
                x-data="gaClaimForm"
            >
                <script type="application/json" data-alpine-config>{!! json_encode($finResubmitFormConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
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
                            class="ui-select tw:min-h-[var(--ui-control-height-md)] @error('claim_type') is-invalid @enderror"
                            required
                            @error('claim_type') aria-invalid="true" aria-describedby="finance-resubmit-claim-type-error" @enderror
                        >
                            @foreach(($claimTypes ?? GaClaim::CLAIM_TYPES) as $type)
                                <option value="{{ $type }}" @selected($finResubmitType === $type)>
                                    {{ GaClaim::claimTypeLabel($type) }}
                                </option>
                            @endforeach
                        </select>
                        @error('claim_type')
                            <p id="finance-resubmit-claim-type-error" class="ui-field-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div x-show="isNotUpd" x-bind:class="updHiddenClass">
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

                <div x-show="isNotUpd">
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

                <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0" x-show="isUpd" x-cloak x-bind:disabled="isNotUpd">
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
        </x-ui.record-pane>
    @endif

    <x-slot:bottom>
        @if($hasLines)
            <x-ui.record-pane id="ga-claim-lines" :active="$bottomActive === 'ga-claim-lines'">
                @include('ga.claims.partials.claim-extras', $extrasUrls + ['extrasSection' => 'lines'])
            </x-ui.record-pane>
        @endif

        @if($hasSettlement)
            <x-ui.record-pane id="ga-claim-settlement" :active="$bottomActive === 'ga-claim-settlement'">
                @include('ga.claims.partials.claim-extras', $extrasUrls + ['extrasSection' => 'settlement'])
            </x-ui.record-pane>
        @endif

        <x-ui.record-pane id="ga-claim-documents" :active="$bottomActive === 'ga-claim-documents'">
            <h2 class="tw:sr-only">{{ __('ga.verification.supporting_private') }}</h2>
            @if($documentGrid === null)
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.verification.empty_documents') }}</p>
            @else
                <x-ui.ag-grid
                    id="gaClaimDocumentsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    :columns="$documentGrid['columns']"
                    :initial-rows="$documentGrid['rows']"
                    :local-total="$documentGrid['total']"
                    :local-truncated="$documentGrid['truncated']"
                    :aria-label="__('ga.verification.supporting_private')"
                    :qbe-open="false"
                />
            @endif
        </x-ui.record-pane>

        <x-ui.record-pane id="ga-claim-timeline" :active="$bottomActive === 'ga-claim-timeline'">
            <x-ui.card :title="__('local_invoice.labels.status_history')">
            <ol class="tw:m-0 tw:p-0 tw:list-none tw:grid tw:gap-2 tw:text-ui-xs">
                @forelse($claim->statusHistories as $hist)
                    <li class="tw:p-2 tw:rounded-sm tw:bg-surface-container">
                        <div class="tw:flex tw:justify-between tw:gap-3">
                            <strong>{{ GaClaim::eventLabel($hist->event) }}</strong>
                            <span class="tw:text-on-surface-variant">{{ $regionalFormatter->timestamp($hist->created_at, 'short_datetime') }}</span>
                        </div>
                        <div class="tw:text-on-surface-variant">{{ __('ga.detail.actor', ['name' => $hist->actor?->name ?? __('ga.detail.system')]) }}</div>
                        @if($hist->notes)
                            <div class="tw:mt-1 tw:italic">{{ $hist->notes }}</div>
                        @endif
                    </li>
                @empty
                    <li class="tw:text-on-surface-variant">{{ __('local_invoice.empty.activity') }}</li>
                @endforelse
            </ol>
            </x-ui.card>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

@if($claim->isPendingDeptHead() && auth()->user()?->can('decideAsDeptHead', $claim))
    @include('dept-head.approvals._decision-modals', [
        'claim' => $claim,
        'returnTo' => 'finance_ga_claim',
    ])
@endif
@endsection
