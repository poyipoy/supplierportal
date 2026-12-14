@extends('layouts.app')
@section('title', __('ga.dept_head.detail_page_title', ['number' => $claim->claim_number]))
@section('page-title', $claim->claim_number)

@php
    use App\Models\GaClaim;
    use App\Support\Pdf\FormDocument;
    use App\Support\StatusHelper;

    $claim->loadMissing(['entertainmentDetails.relations', 'updItems', 'advanceClaim.entertainmentDetails.relations']);
    $voucher = $claim->paymentVoucher;
    $voucherNumber = $voucher?->voucher_number ?? '-';
    $claimBank = $claim->resolvedBankDetails();
    $departmentName = $claim->resolvedDepartmentName() ?? '-';
    $headName = $claim->department?->head?->name ?? $claim->department?->head?->user?->name ?? '-';

    $entertainmentCount = $claim->resolvedEntertainmentDetails()->count();
    $hasLines = $claim->isUpd() || $claim->updItems->isNotEmpty() || $claim->isEntertainmentSales() || $entertainmentCount > 0;
    $hasSettlement = $claim->isAdvanceRequest() || ($claim->isAdvanceShortfall() && $claim->advanceClaim !== null);

    $topTabs = [['id' => 'dh-record', 'label' => __('ga.record.tab_claim')]];
    $bottomTabs = [];
    if ($hasLines) {
        $bottomTabs[] = ['id' => 'dh-lines', 'label' => __('ga.record.tab_lines'), 'count' => $claim->updItems->count() ?: $entertainmentCount];
    }
    if ($hasSettlement) {
        $bottomTabs[] = ['id' => 'dh-settlement', 'label' => __('ga.record.tab_settlement')];
    }
    $bottomTabs[] = ['id' => 'dh-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $claim->documents->count()];
    $bottomTabs[] = ['id' => 'dh-timeline', 'label' => __('common.record_workspace.tab_timeline'), 'count' => $claim->statusHistories->count()];
    $bottomActive = $bottomTabs[0]['id'];

    $documentGrid = $claim->documents->isEmpty()
        ? null
        : \App\Support\Grid\MmtSatelliteLocalGrids::gaClaimDocuments($claim->documents, $regionalFormatter);
    $extrasData = ['claim' => $claim, 'settleUrl' => null, 'verifyUrl' => null, 'nominativePrintUrl' => null];
@endphp

@section('content')
<x-ui.record-workspace
    id="dept-head-claim-ws"
    storage-key="dept-head.claim"
    :top-tabs="$topTabs"
    top-active="dh-record"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$claim->claim_number"
            :description="__('ga.detail.description', ['name' => $claim->employee?->name, 'department' => $departmentName, 'type' => $claim->typeDisplay()])"
            :eyebrow="__('ga.dept_head.eyebrow')"
            :record-nav="$recordNav ?? null"
            menu-id="dept-head-claim-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)" size="md">
                    {{ StatusHelper::gaClaimLabel($claim->status) }}
                </x-ui.status-chip>
                @if($isEscalated)
                    <x-ui.status-chip tone="info">{{ __('ga.dept_head.badges.escalated') }}</x-ui.status-chip>
                @endif
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route('dept-head.approvals.index')" variant="outline" size="sm">
                    <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                    {{ __('ga.dept_head.actions.back_queue') }}
                </x-ui.button>
                @if($canDecide)
                    <x-ui.button type="button" variant="danger-outline" size="sm" data-ui-modal-open="#deptHeadRejectModal">
                        <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                        {{ __('ga.dept_head.actions.reject') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#deptHeadApproveModal">
                        <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                        {{ __('ga.dept_head.actions.approve') }}
                    </x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    <x-ui.record-pane id="dh-record" :active="true">
        @if(session('success'))
            <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
        @endif

        @if($errors->any() || $errors->deptHeadApprove->any() || $errors->deptHeadReject->any())
            <x-ui.alert tone="error" :title="__('js.async_form.errors_title')">
                <ul class="tw:m-0 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                    @foreach($errors->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                    @foreach($errors->deptHeadApprove->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                    @foreach($errors->deptHeadReject->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                </ul>
            </x-ui.alert>
        @endif

        {{-- Contextual Status Banners --}}
        @if($claim->isPendingDeptHead())
            @if($isEscalated)
                <x-ui.alert tone="info" :title="__('ga.dept_head.banners.escalated_title')">
                    <p class="tw:m-0">{{ __('ga.dept_head.banners.escalated_body', ['department' => $departmentName]) }}</p>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs">{{ __('ga.dept_head.banners.pending_body', ['voucher' => $voucherNumber]) }}</p>
                </x-ui.alert>
            @else
                <x-ui.alert tone="warning" :title="__('ga.dept_head.banners.pending_title')">
                    <p class="tw:m-0">{{ __('ga.dept_head.banners.pending_body', ['voucher' => $voucherNumber]) }}</p>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs">{{ __('ga.dept_head.banners.pending_target', ['department' => $departmentName, 'head' => $headName]) }}</p>
                </x-ui.alert>
            @endif
        @elseif($claim->dept_head_approved_at)
            <x-ui.alert tone="success" :title="__($claim->dept_head_escalated ? 'ga.dept_head.banners.approved_escalated_title' : 'ga.dept_head.banners.approved_title')">
                {{ __('ga.dept_head.banners.approved_body', [
                    'name' => $claim->deptHeadApprover?->name ?? '-',
                    'date' => $regionalFormatter->timestamp($claim->dept_head_approved_at),
                    'voucher' => $voucherNumber,
                ]) }}
            </x-ui.alert>
        @elseif($claim->dept_head_rejected_at)
            <x-ui.alert tone="error" :title="__($claim->dept_head_escalated ? 'ga.dept_head.banners.rejected_escalated_title' : 'ga.dept_head.banners.rejected_title')">
                <div class="tw:grid tw:gap-1">
                    <div>
                        {{ __('ga.dept_head.banners.rejected_body', [
                            'name' => $claim->deptHeadRejector?->name ?? '-',
                            'date' => $regionalFormatter->timestamp($claim->dept_head_rejected_at),
                            'voucher' => $voucherNumber,
                        ]) }}
                    </div>
                    @if($voucher?->void_reason)
                        <div class="tw:text-ui-xs"><strong>{{ __('ga.dept_head.modals.reject_reason_label') }}:</strong> {{ $voucher->void_reason }}</div>
                    @endif
                </div>
            </x-ui.alert>
        @endif

        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('ga.detail.number')" :value="$claim->claim_number" :numeric="true" />
                <x-ui.record-field :label="__('ga.labels.submission_date')" :value="$regionalFormatter->date($claim->claim_date, 'human')" />
                <x-ui.record-field :label="__('ga.labels.employee_payee')" :value="$claim->employee?->name" />
                <x-ui.record-field :label="__('local_invoice.labels.department')" :value="$departmentName" />
                <x-ui.record-field :label="__('ga.labels.claim_type')" :value="$claim->typeDisplay()" />
                <x-ui.record-field :label="__('payment_voucher.fields.company_branch')" :value="FormDocument::branchLabel($claim->resolvedCompanyBranch())" />
                <x-ui.record-field :label="__('ga.advance.amount')" :numeric="true">
                    <strong class="tw:text-primary">Rp {{ $regionalFormatter->money($claim->amount, 2) }}</strong>
                </x-ui.record-field>
                @if($claim->description)
                    <x-ui.record-field :label="__('ga.advance.purpose')" :wide="true">
                        <span class="tw:whitespace-pre-line">{{ $claim->description }}</span>
                    </x-ui.record-field>
                @endif
            </x-ui.record-fields>

            <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-4">
                <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                    <x-ui.record-field :label="__('ga.labels.claim_status')">
                        <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)">{{ StatusHelper::gaClaimLabel($claim->status) }}</x-ui.status-chip>
                        @if($isEscalated)
                            <x-ui.status-chip tone="info">{{ __('ga.dept_head.badges.escalated') }}</x-ui.status-chip>
                        @endif
                    </x-ui.record-field>
                </x-ui.record-fields>

                <section aria-labelledby="dh-decision-title">
                    <h2 id="dh-decision-title" class="tw:m-0 tw:mb-1 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('ga.dept_head.panel.title') }}</h2>
                    @if($decisionReason === 'self_approval' && ! $canDecide)
                        <x-ui.alert tone="info">{{ __('ga.dept_head.banners.self_claim_notice') }}</x-ui.alert>
                    @elseif(! $canDecide)
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.dept_head.panel.no_action_needed') }}</p>
                    @endif
                    @if($claim->dept_head_approved_at || $claim->dept_head_rejected_at)
                        <x-ui.record-fields>
                            <x-ui.record-field
                                :label="__($claim->dept_head_approved_at ? 'ga.dept_head.panel.approved_by' : 'ga.dept_head.panel.rejected_by')"
                                :value="$claim->dept_head_approved_at ? ($claim->deptHeadApprover?->name ?? '-') : ($claim->deptHeadRejector?->name ?? '-')"
                            />
                            <x-ui.record-field :label="__('ga.dept_head.panel.decided_at')" :value="$regionalFormatter->timestamp($claim->dept_head_approved_at ?? $claim->dept_head_rejected_at)" :numeric="true" />
                        </x-ui.record-fields>
                    @endif
                </section>

                @if($voucher)
                    <div>
                        <x-ui.record-fields :title="__('ga.dept_head.panel.voucher_summary')">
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
                                :print-url="route('dept-head.approvals.voucher.print', $claim)"
                                :download-url="route('dept-head.approvals.voucher.print', $claim)"
                                :print-label="__('payment_voucher.actions.print_pdf').' ('.$voucherNumber.')'"
                                print-variant="outline"
                                id-prefix="dept-head-claim-branch"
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

    <x-slot:bottom>
        @if($hasLines)
            <x-ui.record-pane id="dh-lines" :active="$bottomActive === 'dh-lines'">
                @include('ga.claims.partials.claim-extras', $extrasData + ['extrasSection' => 'lines'])
            </x-ui.record-pane>
        @endif

        @if($hasSettlement)
            <x-ui.record-pane id="dh-settlement" :active="$bottomActive === 'dh-settlement'">
                @include('ga.claims.partials.claim-extras', $extrasData + ['extrasSection' => 'settlement'])
            </x-ui.record-pane>
        @endif

        <x-ui.record-pane id="dh-documents" :active="$bottomActive === 'dh-documents'">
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

        <x-ui.record-pane id="dh-timeline" :active="$bottomActive === 'dh-timeline'">
            <x-ui.card :title="__('local_invoice.labels.status_history')">
            <ol class="tw:m-0 tw:p-0 tw:list-none tw:grid tw:gap-2 tw:text-ui-xs">
                @forelse($claim->statusHistories as $hist)
                    <li class="tw:p-2.5 tw:rounded-ui-sm tw:bg-surface-container">
                        <div class="tw:flex tw:justify-between tw:gap-2">
                            <strong class="tw:text-on-surface">{{ GaClaim::eventLabel($hist->event) }}</strong>
                            <span class="ui-tabular-nums tw:text-on-surface-variant">{{ $regionalFormatter->timestamp($hist->created_at, 'short_datetime') }}</span>
                        </div>
                        <div class="tw:text-on-surface-variant">{{ __('ga.detail.actor', ['name' => $hist->actor?->name ?? __('ga.detail.system')]) }}</div>
                        @if($hist->notes)
                            <div class="tw:mt-1 tw:text-on-surface">{{ $hist->notes }}</div>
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

@if($canDecide)
    @include('dept-head.approvals._decision-modals', [
        'claim' => $claim,
        'returnTo' => 'dept_head',
    ])
@endif
@endsection
