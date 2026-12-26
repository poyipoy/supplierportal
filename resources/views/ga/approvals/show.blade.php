@extends('layouts.app')
@section('title', __('ga.ga_approval.detail_page_title', ['number' => $claim->claim_number]))
@section('page-title', $claim->claim_number)

@php
    use App\Models\GaAdvanceSettlement;
    use App\Models\GaClaim;
    use App\Services\Ga\GaApprovalService;
    use App\Support\Ga\ClaimRules;
    use App\Support\Pdf\FormDocument;
    use App\Support\StatusHelper;

    $voucher = $claim->paymentVoucher;
    $voucherNumber = $voucher?->voucher_number ?? '-';
    $claimBank = $claim->resolvedBankDetails();
    $departmentName = $claim->resolvedDepartmentName() ?? '-';
    $settlement = $claim->advanceSettlement;
    $isSettlementSubject = $subject === GaApprovalService::SUBJECT_SETTLEMENT;
    $isShortfall = $isSettlementSubject && $settlement?->outcome === GaAdvanceSettlement::OUTCOME_SHORTFALL;
    $claimDocuments = $claim->documents->whereNull('ga_advance_settlement_id');
    $reopenRejectModal = $errors->gaReject->any();
    $reopenApproveModal = $errors->gaApprove->any();
    $reopenEditForm = $errors->any() && old('_ga_edit_form') === '1';
    $editPrefill = $editPrefill ?? [];
    $editToday = $today ?? \App\Support\BusinessTime::today()->toDateString();
    $initialEditEntertainmentItems = ClaimRules::initialEntertainmentItemsForForm(old(), $editPrefill);
    $initialEditUpdItems = ClaimRules::initialUpdItemsForForm(old(), $editPrefill);
    $editJsLabels = [
        'eventHeading' => __('ga.entertainment.event_heading', ['index' => ':index']),
        'removeEvent' => __('ga.entertainment.remove_event_aria', ['index' => ':index']),
        'eventAdded' => __('ga.entertainment.event_added'),
        'eventRemoved' => __('ga.entertainment.event_removed'),
        'eventsUnit' => __('ga.entertainment.events_unit'),
        'relationsUnit' => __('ga.entertainment.relations_unit'),
        'relationAdded' => __('ga.entertainment.relation_added'),
        'relationRemoved' => __('ga.entertainment.relation_removed'),
        'rowLabel' => __('ga.entertainment.row_label'),
        'removeRelation' => __('ga.entertainment.remove_relation'),
        'completenessCount' => __('ga.entertainment.completeness_count'),
        'updRowAdded' => __('ga.upd.row_added'),
        'updRowRemoved' => __('ga.upd.row_removed'),
        'updRemoveRow' => __('ga.upd.remove_row'),
        'updLineCount' => __('ga.upd.line_count', ['count' => ':count']),
        'updRowHeading' => __('ga.upd.row_heading', ['index' => ':index']),
        'outcomeRefund' => __('ga.settlement.outcome_refund'),
        'outcomeShortfall' => __('ga.settlement.outcome_shortfall'),
        'outcomeBalanced' => __('ga.settlement.outcome_balanced'),
        'outcomePending' => __('ga.settlement.outcome_pending'),
    ];
    $gaSettlementEditConfig = [
        'advanceAmount' => (string) $claim->amount,
        'realization' => (string) old('realization_amount', $editPrefill['realization_amount'] ?? ''),
        'isEntertainment' => true,
        'hasRefundProof' => (bool) ($hasRefundProof ?? false),
        'otherType' => (string) config('ga_claims.entertainment_other_type', 'other'),
        'items' => $initialEditEntertainmentItems,
        'maxItems' => (int) config('ga_claims.max_entertainment_items', 25),
        'maxRelations' => (int) config('ga_claims.max_relations', 20),
        'relationSearchUrl' => $relationSearchUrl,
        'labels' => $editJsLabels,
    ];
    $gaClaimEditConfig = [
        'claimType' => $claim->claim_type,
        'otherType' => (string) config('ga_claims.entertainment_other_type', 'other'),
        'items' => $initialEditEntertainmentItems,
        'maxItems' => (int) config('ga_claims.max_entertainment_items', 25),
        'maxRelations' => (int) config('ga_claims.max_relations', 20),
        'relationSearchUrl' => $relationSearchUrl,
        'updPeriod' => (string) old('upd_period', $editPrefill['upd_period'] ?? ''),
        'updNpk' => (string) old('upd_npk', $editPrefill['upd_npk'] ?? ''),
        'updItems' => $initialEditUpdItems,
        'defaultDate' => $editToday,
        'labels' => $editJsLabels,
    ];
    $isEditedByGa = $claim->isEditedByGa() || ($settlement?->isEditedByGa() ?? false);
    $editedByName = $isSettlementSubject
        ? ($settlement?->gaEditor?->name ?? $claim->gaEditor?->name ?? 'GA')
        : ($claim->gaEditor?->name ?? $settlement?->gaEditor?->name ?? 'GA');
    $editedAt = $isSettlementSubject
        ? ($settlement?->ga_edited_at ?? $claim->ga_edited_at)
        : ($claim->ga_edited_at ?? $settlement?->ga_edited_at);
    $gaShortfallClaim = $settlement?->shortfallClaim;

    $approveConsequence = match (true) {
        $isShortfall => __('ga.ga_approval.modals.approve_settlement_shortfall', ['claim' => $claim->claim_number]),
        $isSettlementSubject => __('ga.ga_approval.modals.approve_settlement_finance', ['claim' => $claim->claim_number]),
        $voucher !== null => __('ga.ga_approval.modals.approve_voucher', ['claim' => $claim->claim_number, 'voucher' => $voucherNumber]),
        default => __('ga.ga_approval.modals.approve_finance', ['claim' => $claim->claim_number]),
    };
    $rejectConsequence = $isSettlementSubject
        ? __('ga.ga_approval.modals.reject_settlement', ['claim' => $claim->claim_number])
        : ($voucher !== null
            ? __('ga.ga_approval.modals.reject_voucher', ['claim' => $claim->claim_number, 'voucher' => $voucherNumber])
            : __('ga.ga_approval.modals.reject_claim', ['claim' => $claim->claim_number]));
@endphp
@php
    $claim->loadMissing(['advanceClaim.entertainmentDetails.relations']);
    $entertainmentCount = $claim->resolvedEntertainmentDetails()->count();
    $hasLines = $claim->isUpd() || $claim->updItems->isNotEmpty() || $claim->isEntertainmentSales() || $entertainmentCount > 0;
    $hasSettlement = $claim->isAdvanceRequest() || ($claim->isAdvanceShortfall() && $claim->advanceClaim !== null);

    $topTabs = [['id' => 'gaa-record', 'label' => __('ga.record.tab_claim')]];
    if ($canDecide) {
        $topTabs[] = ['id' => 'gaa-edit', 'label' => __('ga.ga_approval.edit.open_button')];
    }
    $topActive = $canDecide && $reopenEditForm ? 'gaa-edit' : 'gaa-record';

    $bottomTabs = [];
    if ($hasLines) {
        $bottomTabs[] = ['id' => 'gaa-lines', 'label' => __('ga.record.tab_lines'), 'count' => $claim->updItems->count() ?: $entertainmentCount];
    }
    if ($hasSettlement) {
        $bottomTabs[] = ['id' => 'gaa-settlement', 'label' => __('ga.record.tab_settlement')];
    }
    $bottomTabs[] = ['id' => 'gaa-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $claimDocuments->count()];
    $bottomTabs[] = ['id' => 'gaa-timeline', 'label' => __('common.record_workspace.tab_timeline'), 'count' => $claim->statusHistories->count()];
    $bottomActive = $isSettlementSubject && $hasSettlement ? 'gaa-settlement' : $bottomTabs[0]['id'];

    $documentGrid = $claimDocuments->isEmpty()
        ? null
        : \App\Support\Grid\MmtSatelliteLocalGrids::gaClaimDocuments($claimDocuments, $regionalFormatter);
    $extrasData = [
        'claim' => $claim,
        'settleUrl' => null,
        'verifyUrl' => null,
        'nominativePrintUrl' => $voucher ? route('ga.approvals.voucher.print', $claim) : null,
        'shortfallShowUrl' => $gaShortfallClaim ? route('ga.payment-vouchers.claims.show', $gaShortfallClaim) : null,
        'shortfallPrintUrl' => $gaShortfallClaim?->paymentVoucher ? route('ga.payment-vouchers.claims.voucher.print', $gaShortfallClaim) : null,
    ];
@endphp

@section('content')
<x-ui.record-workspace
    id="ga-approval-ws"
    storage-key="ga.approval"
    :default-ratio="50"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$claim->claim_number"
            :description="__('ga.detail.description', ['name' => $claim->employee?->name, 'department' => $departmentName, 'type' => $claim->typeDisplay()])"
            :eyebrow="__('ga.ga_approval.eyebrow')"
            :record-nav="$recordNav ?? null"
            menu-id="ga-approval-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)" size="md">
                    {{ StatusHelper::gaClaimLabel($claim->status) }}
                </x-ui.status-chip>
                @if($settlement)
                    <x-ui.status-chip :tone="$settlement->statusEnum()->tone()">
                        {{ __('ga.ga_approval.badges.settlement') }}: {{ $settlement->statusEnum()->label() }}
                    </x-ui.status-chip>
                @endif
                @if($isEditedByGa)
                    <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.edited_badge') }}</x-ui.status-chip>
                @endif
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route('ga.approvals.index')" variant="outline" size="sm">
                    <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                    {{ __('ga.ga_approval.actions.back_queue') }}
                </x-ui.button>
                @if($canDecide)
                    <x-ui.button type="button" variant="danger-outline" size="sm" data-ui-modal-open="#gaRejectModal">
                        <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                        {{ $isSettlementSubject ? __('ga.ga_approval.actions.return_settlement') : __('ga.ga_approval.actions.reject') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#gaApproveModal">
                        <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                        {{ __('ga.ga_approval.actions.approve') }}
                    </x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    <x-ui.record-pane id="gaa-record" :active="$topActive === 'gaa-record'">
    @if(session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif
    @if($topActive === 'gaa-record')
    @if($errors->any() || $errors->gaApprove->any() || $errors->gaReject->any())
        <x-ui.alert tone="error" :title="__('js.async_form.errors_title')">
            <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                @foreach([...$errors->all(), ...$errors->gaApprove->all(), ...$errors->gaReject->all()] as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @endif
    @endif
    @if($isEditedByGa && $editedAt)
        <x-ui.alert tone="info">
            <span class="tw:italic">
                {{ __('ga.ga_approval.edit.edited_meta', [
                    'name' => $editedByName,
                    'date' => $regionalFormatter->timestamp($editedAt),
                ]) }}
            </span>
        </x-ui.alert>
    @endif

    {{-- Contextual status banner --}}
    @if($subject === GaApprovalService::SUBJECT_CLAIM)
        <x-ui.alert tone="warning" :title="__('ga.ga_approval.banners.pending_title')">
            {{ $voucher !== null
                ? __('ga.ga_approval.banners.pending_voucher_body', ['voucher' => $voucherNumber])
                : __('ga.ga_approval.banners.pending_finance_body') }}
        </x-ui.alert>
    @elseif($isSettlementSubject)
        <x-ui.alert tone="warning" :title="__('ga.ga_approval.banners.settlement_pending_title')">
            {{ __('ga.ga_approval.banners.settlement_pending_body', ['outcome' => GaAdvanceSettlement::outcomeLabel($settlement?->outcome)]) }}
        </x-ui.alert>
    @elseif($claim->ga_approved_at)
        <x-ui.alert tone="success" :title="__('ga.ga_approval.banners.approved_title')">
            {{ __('ga.ga_approval.banners.decided_body', ['name' => $claim->gaApprover?->name ?? '-', 'date' => $regionalFormatter->timestamp($claim->ga_approved_at)]) }}
        </x-ui.alert>
    @elseif($claim->ga_rejected_at)
        <x-ui.alert tone="error" :title="__('ga.ga_approval.banners.rejected_title')">
            <div class="tw:grid tw:gap-1">
                <div>{{ __('ga.ga_approval.banners.decided_body', ['name' => $claim->gaRejector?->name ?? '-', 'date' => $regionalFormatter->timestamp($claim->ga_rejected_at)]) }}</div>
                @if($voucher?->void_reason)
                    <div class="tw:text-ui-xs"><strong>{{ __('ga.ga_approval.modals.reject_reason_label') }}:</strong> {{ $voucher->void_reason }}</div>
                @endif
            </div>
        </x-ui.alert>
    @elseif($settlement?->ga_approved_at)
        <x-ui.alert tone="success" :title="__('ga.ga_approval.banners.settlement_approved_title')">
            {{ __('ga.ga_approval.banners.decided_body', ['name' => $settlement->gaApprover?->name ?? '-', 'date' => $regionalFormatter->timestamp($settlement->ga_approved_at)]) }}
        </x-ui.alert>
    @endif

        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('ga.detail.number')" :value="$claim->claim_number" :numeric="true" />
                <x-ui.record-field :label="__('payment_voucher.labels.voucher_number')" :value="$voucherNumber" :numeric="true" />
                <x-ui.record-field :label="__('ga.labels.submission_date')" :value="$regionalFormatter->date($claim->claim_date, 'human')" />
                <x-ui.record-field :label="__('ga.labels.employee_payee')" :value="$claim->employee?->name" />
                <x-ui.record-field :label="__('local_invoice.labels.department')" :value="$departmentName" />
                <x-ui.record-field :label="__('ga.ga_approval.table.type')" :value="$claim->typeDisplay()" />
                <x-ui.record-field :label="__('payment_voucher.fields.company_branch')" :value="FormDocument::branchLabel($claim->resolvedCompanyBranch())" />
                <x-ui.record-field :label="__('ga.ga_approval.labels.submitted_by')" :value="$claim->submitter?->name" />
                <x-ui.record-field :label="__('ga.ga_approval.labels.claim_amount')" :numeric="true">
                    <strong class="tw:text-primary">Rp {{ $regionalFormatter->money($claim->amount, 2) }}</strong>
                </x-ui.record-field>
                @if($claim->description)
                    <x-ui.record-field :label="__('ga.ga_approval.labels.description')" :wide="true">
                        <span class="tw:whitespace-pre-line">{{ $claim->description }}</span>
                    </x-ui.record-field>
                @endif
            </x-ui.record-fields>

            <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-4">
                <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                    <x-ui.record-field :label="__('ga.labels.claim_status')">
                        <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)">{{ StatusHelper::gaClaimLabel($claim->status) }}</x-ui.status-chip>
                        @if($isEditedByGa)
                            <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.edited_badge') }}</x-ui.status-chip>
                        @endif
                    </x-ui.record-field>
                    @if($settlement)
                        <x-ui.record-field :label="__('ga.ga_approval.badges.settlement')">
                            <x-ui.status-chip :tone="$settlement->statusEnum()->tone()">{{ $settlement->statusEnum()->label() }}</x-ui.status-chip>
                        </x-ui.record-field>
                    @endif
                </x-ui.record-fields>

                <section aria-labelledby="gaa-decision-title">
                    <h2 id="gaa-decision-title" class="tw:m-0 tw:mb-1 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('ga.ga_approval.panel.title') }}</h2>
                    @if($canDecide)
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                            {{ $isSettlementSubject ? __('ga.ga_approval.panel.help_settlement') : __('ga.ga_approval.panel.help_claim') }}
                        </p>
                    @elseif($decisionReason === 'self_approval')
                        <x-ui.alert tone="info">{{ __('ga.ga_approval.banners.self_claim_notice') }}</x-ui.alert>
                    @else
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.ga_approval.panel.no_action_needed') }}</p>
                    @endif
                </section>

                @if($voucher)
                    <div>
                        <x-ui.record-fields :title="__('ga.ga_approval.panel.voucher_summary')">
                            <x-ui.record-field :label="__('payment_voucher.labels.voucher_number')" :value="$voucher->voucher_number" :numeric="true" />
                            <x-ui.record-field :label="__('ga.dept_head.panel.voucher_status')">
                                <x-ui.status-chip :tone="StatusHelper::localFinanceTone($voucher->status)">
                                    {{ StatusHelper::localFinanceLabel($voucher->status) }}
                                </x-ui.status-chip>
                            </x-ui.record-field>
                            <x-ui.record-field :label="__('payment_voucher.labels.net_amount')" :value="'Rp '.$regionalFormatter->money($voucher->net_amount, 2)" :numeric="true" />
                        </x-ui.record-fields>
                        <div class="tw:mt-2">
                            <x-payment.branch-header-picker
                                mode="print-toolbar"
                                :selected="$voucher->resolvedCompanyBranch()"
                                :print-url="route('ga.approvals.voucher.print', $claim)"
                                :download-url="route('ga.approvals.voucher.print', $claim)"
                                :print-label="__('payment_voucher.actions.print_pdf').' ('.$voucherNumber.')'"
                                print-variant="outline"
                                id-prefix="ga-approval-claim-branch"
                            />
                        </div>
                    </div>
                @endif
            </div>

            <x-ui.record-fields :title="__('ga.verification.bank_destination')">
                <x-ui.record-field :label="__('common.labels_review.bank_label')" :value="$claimBank['bank_name']" />
                <x-ui.record-field :label="__('ga.detail.bank_number')" :value="$claimBank['account_number']" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.labels.account_name')" :value="$claimBank['account_holder_name']" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: GA correction form (for a pending claim or a pending settlement). --}}
    @if($canDecide)
        <x-ui.record-pane id="gaa-edit" :active="$topActive === 'gaa-edit'">
            <div id="gaInlineEditPanel" class="tw:grid tw:gap-3 tw:max-w-5xl">
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ $isSettlementSubject ? __('ga.ga_approval.edit.settlement_title') : __('ga.ga_approval.edit.title') }}</h2>
                    <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.editing_badge') }}</x-ui.status-chip>
                </div>
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ $isSettlementSubject ? __('ga.ga_approval.edit.help_settlement') : __('ga.ga_approval.edit.help_claim') }}</p>
    @if($topActive === 'gaa-edit')
    @if($errors->any() || $errors->gaApprove->any() || $errors->gaReject->any())
        <x-ui.alert tone="error" :title="__('js.async_form.errors_title')">
            <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                @foreach([...$errors->all(), ...$errors->gaApprove->all(), ...$errors->gaReject->all()] as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @endif
    @endif
                @if($isSettlementSubject)
                    <form
                        method="POST"
                        action="{{ route('ga.approvals.update', $claim) }}"
                        data-async-submit
                        class="tw:grid tw:gap-5"
                        x-data="gaSettlementForm"
                        x-on:input.debounce.200ms="refresh"
                        x-on:change="handleRelationSearchChange($event)"
                    >
                        <script type="application/json" data-alpine-config>{!! json_encode($gaSettlementEditConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="_ga_edit_form" value="1">

                        <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3.5 tw:py-2.5 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                            <p role="status" aria-live="polite" class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface" x-text="outcomeMessage"></p>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                                {{ __('ga.settlement.advance_amount') }}: <strong>Rp {{ $regionalFormatter->money($claim->amount, 2) }}</strong>
                            </span>
                        </div>

                        @include('ga.claims.partials.entertainment-fields', [
                            'prefill' => $editPrefill,
                            'idPrefix' => 'ga-edit-stl-ent',
                            'valueName' => null,
                            'showDescriptionField' => false,
                            'relationSearchUrl' => $relationSearchUrl,
                            'relationAllowCustom' => true,
                            'today' => $editToday,
                        ])

                        {{-- Shortfall destination bank + note when realization exceeds advance --}}
                        <div x-show="isShortfall" x-cloak class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3.5">
                            <div class="tw:grid tw:gap-1.5">
                                <label for="ga-edit-shortfall-bank" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('ga.settlement.shortfall_account') }}
                                </label>
                                <select
                                    id="ga-edit-shortfall-bank"
                                    name="shortfall_bank_account_id"
                                    class="ui-select ui-select--sm"
                                >
                                    @foreach($bankAccounts as $bank)
                                        <option
                                            value="{{ $bank->id }}"
                                            @selected((string) old('shortfall_bank_account_id', $editPrefill['shortfall_bank_account_id'] ?? '') === (string) $bank->id)
                                        >
                                            {{ $bank->bank_name }} · {{ $bank->account_number }} ({{ $bank->account_holder_name }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <x-ui.input
                                name="shortfall_note"
                                id="ga-edit-shortfall-note"
                                :label="__('ga.settlement.shortfall_note')"
                                :value="old('shortfall_note', $editPrefill['shortfall_note'] ?? '')"
                                maxlength="1000"
                            />
                        </div>

                        {{-- Refund date + warning when realization < advance --}}
                        <div x-show="isRefund" x-cloak class="tw:grid tw:gap-3">
                            <div class="tw:sm:max-w-xs">
                                <x-ui.date-picker
                                    name="refund_transfer_date"
                                    id="ga-edit-refund-date"
                                    :label="__('ga.settlement.refund_transfer_date')"
                                    :value="old('refund_transfer_date', $editPrefill['refund_transfer_date'] ?? '')"
                                    :max="$editToday"
                                />
                            </div>
                            @if(! $hasRefundProof)
                                <x-ui.alert tone="warning" :title="__('ga.ga_approval.edit.refund_warning_title')">
                                    {{ __('ga.ga_approval.edit.refund_warning_body') }}
                                </x-ui.alert>
                                <x-ui.textarea
                                    name="reason"
                                    id="ga-edit-return-reason"
                                    :label="__('ga.ga_approval.edit.return_reason_label')"
                                    :placeholder="__('ga.ga_approval.edit.return_reason_placeholder')"
                                    :value="old('reason', '')"
                                    rows="2"
                                    maxlength="1000"
                                />
                            @endif
                        </div>

                        <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                            <x-ui.textarea
                                name="remarks"
                                id="ga-edit-settlement-remarks"
                                :label="__('ga.settlement.remarks')"
                                :value="old('remarks', $editPrefill['remarks'] ?? '')"
                                rows="2"
                                maxlength="1000"
                            />
                            <div>
                                <x-ui.textarea
                                    name="notes"
                                    id="ga-edit-settlement-notes"
                                    :label="__('ga.ga_approval.edit.approve_notes_label')"
                                    :placeholder="__('ga.ga_approval.modals.approve_notes_placeholder')"
                                    :value="old('notes', '')"
                                    rows="2"
                                    maxlength="1000"
                                />
                            </div>
                        </div>

                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-3.5">
                            <x-ui.button type="button" variant="ghost" size="sm" x-on:click="closeApprovalEditPanel">
                                {{ __('ga.ga_approval.edit.close_button') }}
                            </x-ui.button>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                <x-ui.button type="submit" name="save_action" value="save" variant="outline-primary" size="sm">
                                    <x-slot:leading><x-ui.icon name="save" size="sm" /></x-slot:leading>
                                    {{ __('ga.ga_approval.edit.save_only') }}
                                </x-ui.button>
                                <template x-if="showRefundReturnButton">
                                    <x-ui.button type="submit" name="save_action" value="save_and_return" variant="danger-outline" size="sm">
                                        <x-slot:leading><x-ui.icon name="rotate-ccw" size="sm" /></x-slot:leading>
                                        {{ __('ga.ga_approval.edit.save_and_return') }}
                                    </x-ui.button>
                                </template>
                                <x-ui.button type="submit" name="save_action" value="save_and_approve" variant="primary" size="sm">
                                    <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                                    {{ __('ga.ga_approval.edit.save_and_approve') }}
                                </x-ui.button>
                            </div>
                        </div>
                    </form>
                @else
                    <form
                        method="POST"
                        action="{{ route('ga.approvals.update', $claim) }}"
                        data-async-submit
                        class="tw:grid tw:gap-5"
                        x-data="gaClaimForm"
                        x-on:input.debounce.200ms="refresh"
                        x-on:change="handleRelationSearchChange($event)"
                    >
                        <script type="application/json" data-alpine-config>{!! json_encode($gaClaimEditConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="_ga_edit_form" value="1">

                        <x-payment.branch-header-picker
                            mode="form"
                            :selected="old('company_branch', $editPrefill['company_branch'] ?? $claim->resolvedCompanyBranch())"
                            id-prefix="ga-edit-branch"
                        />

                        @if($claim->isEntertainmentSales())
                            @include('ga.claims.partials.entertainment-fields', [
                                'prefill' => $editPrefill,
                                'idPrefix' => 'ga-edit-ent',
                                'valueName' => 'amount',
                                'showDescriptionField' => false,
                                'relationSearchUrl' => $relationSearchUrl,
                                'relationAllowCustom' => true,
                                'today' => $editToday,
                            ])
                        @elseif($claim->isUpd())
                            @include('ga.claims.partials.upd-fields', [
                                'prefill' => $editPrefill,
                                'idPrefix' => 'ga-edit-upd',
                                'valueName' => 'amount',
                                'showDescriptionField' => false,
                                'today' => $editToday,
                            ])
                        @else
                            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                                <x-ui.date-picker
                                    name="claim_date"
                                    id="ga-edit-claim-date"
                                    :label="__('ga.form.event_date')"
                                    :value="old('claim_date', $editPrefill['claim_date'] ?? '')"
                                    :max="$editToday"
                                    required
                                />
                                <x-ui.input
                                    name="amount"
                                    id="ga-edit-amount"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    :label="__('ga.form.amount')"
                                    :value="old('amount', $editPrefill['amount'] ?? '')"
                                    required
                                    data-unit="IDR"
                                    class="ui-tabular-nums"
                                />
                            </div>
                        @endif

                        <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                            <x-ui.textarea
                                name="description"
                                id="ga-edit-description"
                                :label="__('ga.ga_approval.labels.description')"
                                :value="old('description', $editPrefill['description'] ?? '')"
                                rows="2"
                                maxlength="1000"
                            />
                            <x-ui.textarea
                                name="notes"
                                id="ga-edit-approve-notes"
                                :label="__('ga.ga_approval.edit.approve_notes_label')"
                                :placeholder="__('ga.ga_approval.modals.approve_notes_placeholder')"
                                :value="old('notes', '')"
                                rows="2"
                                maxlength="1000"
                            />
                        </div>

                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-3.5">
                            <x-ui.button type="button" variant="ghost" size="sm" x-on:click="closeApprovalEditPanel">
                                {{ __('ga.ga_approval.edit.close_button') }}
                            </x-ui.button>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                <x-ui.button type="submit" name="save_action" value="save" variant="outline-primary" size="sm">
                                    <x-slot:leading><x-ui.icon name="save" size="sm" /></x-slot:leading>
                                    {{ __('ga.ga_approval.edit.save_only') }}
                                </x-ui.button>
                                <x-ui.button type="submit" name="save_action" value="save_and_approve" variant="primary" size="sm">
                                    <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                                    {{ __('ga.ga_approval.edit.save_and_approve') }}
                                </x-ui.button>
                            </div>
                        </div>
                    </form>
                @endif
            </div>
        </x-ui.record-pane>
    @endif

    <x-slot:bottom>
        @if($hasLines)
            <x-ui.record-pane id="gaa-lines" :active="$bottomActive === 'gaa-lines'">
                @include('ga.claims.partials.claim-extras', $extrasData + ['extrasSection' => 'lines'])
            </x-ui.record-pane>
        @endif

        @if($hasSettlement)
            <x-ui.record-pane id="gaa-settlement" :active="$bottomActive === 'gaa-settlement'">
                @include('ga.claims.partials.claim-extras', $extrasData + ['extrasSection' => 'settlement'])
            </x-ui.record-pane>
        @endif

        <x-ui.record-pane id="gaa-documents" :active="$bottomActive === 'gaa-documents'">
            <h2 class="tw:sr-only">{{ __('ga.labels.supporting_documents') }}</h2>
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
                    :aria-label="__('ga.labels.supporting_documents')"
                    :qbe-open="false"
                />
            @endif
        </x-ui.record-pane>

        <x-ui.record-pane id="gaa-timeline" :active="$bottomActive === 'gaa-timeline'">
            <x-ui.card :title="__('local_invoice.labels.status_history')">
            <div class="tw:space-y-2 tw:text-ui-xs">
                    @forelse($claim->statusHistories as $hist)
                        <div class="tw:p-2.5 tw:rounded-ui-sm tw:bg-surface-container">
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <strong class="tw:text-on-surface">{{ GaClaim::eventLabel($hist->event) }}</strong>
                                <span class="ui-tabular-nums tw:text-on-surface-variant">{{ $regionalFormatter->timestamp($hist->created_at, 'short_datetime') }}</span>
                            </div>
                            <div class="tw:text-on-surface-variant">{{ __('ga.detail.actor', ['name' => $hist->actor?->name ?? __('ga.detail.system')]) }}</div>
                            @if($hist->notes)
                                <div class="tw:mt-1 tw:text-on-surface">{{ $hist->notes }}</div>
                            @endif
                        </div>
                    @empty
                        <div class="tw:text-on-surface-variant">{{ __('local_invoice.empty.activity') }}</div>
                    @endforelse
            </div>
            </x-ui.card>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

@if($canDecide)
    {{-- Native Dialog: Approve Confirmation --}}
    <dialog class="ui-native-dialog ui-density-modal" id="gaApproveModal" aria-labelledby="gaApproveTitle" closedby="any"@if($reopenApproveModal) data-reopen-on-load="true"@endif>
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route('ga.approvals.approve', $claim) }}" data-async-submit>
                @csrf
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 id="gaApproveTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('ga.ga_approval.modals.approve_title') }}</h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                        <p class="tw:m-0 tw:text-on-surface">{{ $approveConsequence }}</p>

                        <dl class="tw:m-0 tw:grid tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3">
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <dt class="tw:text-on-surface-variant">{{ __('ga.labels.employee_payee') }}</dt>
                                <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $claim->employee?->name }} ({{ $departmentName }})</dd>
                            </div>
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <dt class="tw:text-on-surface-variant">{{ $isSettlementSubject ? __('ga.ga_approval.labels.realization_amount') : __('ga.ga_approval.labels.claim_amount') }}</dt>
                                <dd class="tw:m-0 ui-tabular-nums tw:font-bold tw:text-primary">Rp {{ $regionalFormatter->money($isSettlementSubject ? $settlement?->realization_amount : $claim->amount, 2) }}</dd>
                            </div>
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <dt class="tw:text-on-surface-variant">{{ __('ga.verification.bank_destination') }}</dt>
                                <dd class="tw:m-0 ui-tabular-nums tw:text-on-surface">{{ $claimBank['bank_name'] }} · {{ $claimBank['account_number'] }}</dd>
                            </div>
                        </dl>

                        <div>
                            <label for="gaa-approve-notes" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.ga_approval.modals.approve_notes_label') }}</label>
                            <textarea
                                id="gaa-approve-notes"
                                name="notes"
                                rows="2"
                                maxlength="1000"
                                class="ui-textarea"
                                placeholder="{{ __('ga.ga_approval.modals.approve_notes_placeholder') }}"
                            >{{ $reopenApproveModal ? old('notes') : '' }}</textarea>
                        </div>
                    </div>
                    <div class="modal-footer tw:gap-2">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('ga.ga_approval.actions.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                            {{ __('ga.ga_approval.actions.confirm_approve') }}
                        </x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Native Dialog: Reject (claim) / Return for revision (settlement) --}}
    <dialog class="ui-native-dialog ui-density-modal" id="gaRejectModal" aria-labelledby="gaRejectTitle" closedby="any"@if($reopenRejectModal) data-reopen-on-load="true"@endif>
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route('ga.approvals.reject', $claim) }}" data-async-submit>
                @csrf
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 id="gaRejectTitle" class="modal-title tw:text-ui-lg tw:font-bold">
                            {{ $isSettlementSubject ? __('ga.ga_approval.modals.return_title') : __('ga.ga_approval.modals.reject_title') }}
                        </h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                        <x-ui.alert :tone="$isSettlementSubject ? 'warning' : 'error'">{{ $rejectConsequence }}</x-ui.alert>

                        <div>
                            <label for="gaa-reject-reason" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('ga.ga_approval.modals.reject_reason_label') }}
                                <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                            </label>
                            <textarea
                                id="gaa-reject-reason"
                                name="reason"
                                rows="3"
                                maxlength="1000"
                                required
                                class="ui-textarea @error('reason', 'gaReject') is-invalid @enderror"
                                placeholder="{{ __('ga.ga_approval.modals.reject_reason_placeholder') }}"
                                aria-describedby="gaa-reject-reason-help @error('reason', 'gaReject') gaa-reject-reason-error @enderror"
                                @error('reason', 'gaReject') aria-invalid="true" @enderror
                            >{{ $reopenRejectModal ? old('reason') : '' }}</textarea>
                            <p id="gaa-reject-reason-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.ga_approval.modals.reject_reason_help') }}</p>
                            @error('reason', 'gaReject')
                                <p id="gaa-reject-reason-error" class="ui-field-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                    <div class="modal-footer tw:gap-2">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('ga.ga_approval.actions.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="danger" size="sm">
                            <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                            {{ $isSettlementSubject ? __('ga.ga_approval.actions.confirm_return') : __('ga.ga_approval.actions.confirm_reject') }}
                        </x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </dialog>

    @if($reopenApproveModal || $reopenRejectModal)
        @push('scripts')
            <script>
                (function () {
                    const selector = @json($reopenRejectModal ? '#gaRejectModal' : '#gaApproveModal');
                    const openModal = function () {
                        const dialog = document.querySelector(selector);
                        if (!dialog) return;
                        if (window.AdasiModal && typeof window.AdasiModal.getOrCreateInstance === 'function') {
                            window.AdasiModal.getOrCreateInstance(dialog)?.show();
                        } else if (typeof dialog.showModal === 'function' && !dialog.open) {
                            dialog.showModal();
                        }
                    };
                    if (document.readyState === 'loading') {
                        document.addEventListener('DOMContentLoaded', openModal, { once: true });
                    } else {
                        openModal();
                    }
                })();
            </script>
        @endpush
    @endif
@endif
@endsection
