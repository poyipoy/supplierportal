@extends('layouts.app')
@section('title', __('ga.dept_head.detail_page_title', ['number' => $claim->claim_number]))
@section('page-title', $claim->claim_number)

@section('content')
@php
    use App\Models\GaClaim;
    use App\Support\Pdf\FormDocument;
    use App\Support\StatusHelper;

    $voucher = $claim->paymentVoucher;
    $voucherNumber = $voucher?->voucher_number ?? '-';
    $claimBank = $claim->resolvedBankDetails();
    $departmentName = $claim->resolvedDepartmentName() ?? '-';
    $headName = $claim->department?->head?->name ?? $claim->department?->head?->user?->name ?? '-';
    $reopenRejectModal = $errors->deptHeadReject->any();
    $reopenApproveModal = $errors->deptHeadApprove->any();
@endphp

<div class="tw:mx-auto tw:max-w-5xl tw:grid tw:gap-6 tw:pb-12">
    <x-ui.page-header
        :title="$claim->claim_number"
        :description="__('ga.detail.description', ['name' => $claim->employee?->name, 'department' => $departmentName, 'type' => $claim->typeDisplay()])"
        :eyebrow="__('ga.dept_head.eyebrow')"
    >
        <x-slot:status>
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)">
                    {{ StatusHelper::gaClaimLabel($claim->status) }}
                </x-ui.status-chip>
                @if($isEscalated)
                    <x-ui.status-chip tone="info">{{ __('ga.dept_head.badges.escalated') }}</x-ui.status-chip>
                @endif
            </div>
        </x-slot:status>

        <x-slot:actions>
            <x-ui.button :href="route('dept-head.approvals.index')" variant="outline" size="sm">
                <x-slot:leading><x-ui.icon name="arrow-left" size="sm" /></x-slot:leading>
                {{ __('ga.dept_head.actions.back_queue') }}
            </x-ui.button>

            @if($voucher)
                <x-payment.branch-header-picker
                    mode="print-toolbar"
                    :selected="$voucher->resolvedCompanyBranch()"
                    :print-url="route('dept-head.approvals.voucher.print', $claim)"
                    :download-url="route('dept-head.approvals.voucher.print', $claim)"
                    :print-label="__('payment_voucher.actions.print_pdf').' ('.$voucherNumber.')'"
                    print-variant="outline"
                    id-prefix="dept-head-claim-branch"
                />
            @endif
        </x-slot:actions>
    </x-ui.page-header>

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

    <div class="tw:grid tw:grid-cols-1 tw:lg:grid-cols-12 tw:gap-6">
        {{-- Left: Advance Payment Details & Audit Trail --}}
        <div class="tw:min-w-0 tw:lg:col-span-8 tw:grid tw:gap-6 tw:content-start">
            <x-ui.card :title="__('ga.labels.details_full')">
                <dl class="tw:m-0 tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-4 tw:text-ui-xs">
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('ga.detail.number') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ $claim->claim_number }}</dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('payment_voucher.labels.voucher_number') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 ui-tabular-nums tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $voucherNumber }}</dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('ga.labels.submission_date') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $regionalFormatter->date($claim->claim_date, 'human') ?? '-' }}</dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('ga.labels.employee_payee') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 tw:font-semibold tw:text-on-surface">{{ $claim->employee?->name ?? '-' }}</dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('local_invoice.labels.department') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 tw:text-on-surface">{{ $departmentName }}</dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('ga.labels.claim_type') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5">
                            <span class="tw:inline-flex tw:px-2 tw:py-0.5 tw:rounded-ui-sm tw:text-ui-xs tw:font-semibold tw:bg-primary/10 tw:text-primary">
                                {{ $claim->typeDisplay() }}
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="tw:text-on-surface-variant">{{ __('payment_voucher.fields.company_branch') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 tw:font-semibold tw:text-on-surface">{{ FormDocument::branchLabel($claim->resolvedCompanyBranch()) }}</dd>
                    </div>
                    <div class="tw:min-w-0 tw:sm:col-span-3 tw:border-t tw:border-outline-variant tw:pt-3">
                        <dt class="tw:text-on-surface-variant">{{ __('ga.advance.amount') }}</dt>
                        <dd class="tw:m-0 tw:mt-0.5 ui-tabular-nums tw:text-lg tw:font-bold tw:text-primary">
                            Rp {{ $regionalFormatter->money($claim->amount, 2) }}
                        </dd>
                    </div>
                    @if($claim->description)
                        <div class="tw:min-w-0 tw:sm:col-span-3 tw:rounded-ui-sm tw:bg-surface-container tw:p-3">
                            <dt class="tw:font-semibold tw:text-on-surface-variant">{{ __('ga.advance.purpose') }}</dt>
                            <dd class="tw:m-0 tw:mt-1 tw:text-on-surface tw:whitespace-pre-line">{{ $claim->description }}</dd>
                        </div>
                    @endif
                </dl>
            </x-ui.card>

            @include('ga.claims.partials.claim-extras', [
                'claim' => $claim,
                'settleUrl' => null,
                'verifyUrl' => null,
                'nominativePrintUrl' => null,
            ])

            @if($claim->documents->isNotEmpty())
                <x-ui.card :title="__('ga.labels.supporting_documents')">
                    <div class="tw:grid tw:gap-2.5">
                        @foreach($claim->documents as $doc)
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3">
                                <div class="tw:flex tw:items-center tw:gap-2.5 tw:min-w-0">
                                    <x-ui.icon name="file-text" size="md" class="tw:text-primary tw:shrink-0" />
                                    <div class="tw:min-w-0">
                                        <span class="tw:block tw:truncate tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ $doc->original_filename }}</span>
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ number_format(((int) $doc->file_size) / 1024, 1) }} KB</span>
                                    </div>
                                </div>
                                <x-ui.button :href="route('ga-claim-documents.show', $doc)" target="_blank" rel="noopener" variant="outline" size="sm">
                                    <x-slot:leading><x-ui.icon name="download" size="sm" /></x-slot:leading>
                                    {{ __('local_invoice.actions.download') }}
                                </x-ui.button>
                            </div>
                        @endforeach
                    </div>
                </x-ui.card>
            @endif

            {{-- Status Timeline --}}
            <x-ui.card :title="__('local_invoice.labels.status_history')">
                <div class="tw:space-y-3 tw:text-ui-xs">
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
        </div>

        {{-- Right: Decision Panel, Voucher Summary, Locked Bank Account --}}
        <div class="tw:min-w-0 tw:lg:col-span-4 tw:grid tw:gap-6 tw:content-start">
            <x-ui.card :title="__('ga.dept_head.panel.title')">
                @if($canDecide)
                    <div class="tw:grid tw:gap-3">
                        @if($makerCheckerBlocked)
                            <x-ui.alert tone="warning">
                                <p class="tw:m-0">{{ __('ga.dept_head.banners.maker_checker_notice') }}</p>
                                @if($canAdminOverride)
                                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs">{{ __('ga.dept_head.banners.maker_checker_admin_override') }}</p>
                                @endif
                            </x-ui.alert>
                        @endif

                        @if(! $makerCheckerBlocked || $canAdminOverride)
                            <x-ui.button type="button" variant="primary" size="md" class="tw:w-full" data-ui-modal-open="#deptHeadApproveModal">
                                <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                                {{ __('ga.dept_head.actions.approve') }}
                            </x-ui.button>

                            <x-ui.button type="button" variant="danger-outline" size="md" class="tw:w-full" data-ui-modal-open="#deptHeadRejectModal">
                                <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                                {{ __('ga.dept_head.actions.reject') }}
                            </x-ui.button>
                        @endif
                    </div>
                @elseif($decisionReason === 'self_approval')
                    <x-ui.alert tone="info">{{ __('ga.dept_head.banners.self_claim_notice') }}</x-ui.alert>
                @else
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.dept_head.panel.no_action_needed') }}</p>
                    @if($claim->dept_head_approved_at || $claim->dept_head_rejected_at)
                        <dl class="tw:m-0 tw:mt-3 tw:grid tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-3 tw:text-ui-xs">
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <dt class="tw:text-on-surface-variant">{{ __($claim->dept_head_approved_at ? 'ga.dept_head.panel.approved_by' : 'ga.dept_head.panel.rejected_by') }}</dt>
                                <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $claim->dept_head_approved_at ? ($claim->deptHeadApprover?->name ?? '-') : ($claim->deptHeadRejector?->name ?? '-') }}</dd>
                            </div>
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <dt class="tw:text-on-surface-variant">{{ __('ga.dept_head.panel.decided_at') }}</dt>
                                <dd class="tw:m-0 ui-tabular-nums tw:text-on-surface">{{ $regionalFormatter->timestamp($claim->dept_head_approved_at ?? $claim->dept_head_rejected_at) }}</dd>
                            </div>
                        </dl>
                    @endif
                @endif
            </x-ui.card>

            @if($voucher)
                <x-ui.card :title="__('ga.dept_head.panel.voucher_summary')">
                    <dl class="tw:m-0 tw:grid tw:gap-2.5 tw:text-ui-xs">
                        <div class="tw:flex tw:justify-between tw:gap-2">
                            <dt class="tw:text-on-surface-variant">{{ __('payment_voucher.labels.voucher_number') }}</dt>
                            <dd class="tw:m-0 ui-tabular-nums tw:font-bold tw:text-on-surface">{{ $voucher->voucher_number }}</dd>
                        </div>
                        <div class="tw:flex tw:justify-between tw:gap-2">
                            <dt class="tw:text-on-surface-variant">{{ __('ga.dept_head.panel.voucher_status') }}</dt>
                            <dd class="tw:m-0">
                                <x-ui.status-chip :tone="StatusHelper::localFinanceTone($voucher->status)">
                                    {{ StatusHelper::localFinanceLabel($voucher->status) }}
                                </x-ui.status-chip>
                            </dd>
                        </div>
                        <div class="tw:flex tw:justify-between tw:gap-2">
                            <dt class="tw:text-on-surface-variant">{{ __('payment_voucher.labels.net_amount') }}</dt>
                            <dd class="tw:m-0 ui-tabular-nums tw:font-bold tw:text-on-surface">Rp {{ $regionalFormatter->money($voucher->net_amount, 2) }}</dd>
                        </div>
                    </dl>
                </x-ui.card>
            @endif

            <x-ui.card :title="__('ga.verification.bank_destination')">
                <dl class="tw:m-0 tw:grid tw:gap-2.5 tw:text-ui-xs">
                    <div class="tw:flex tw:justify-between tw:gap-2">
                        <dt class="tw:text-on-surface-variant">{{ __('common.labels_review.bank_label') }}</dt>
                        <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $claimBank['bank_name'] }}</dd>
                    </div>
                    <div class="tw:flex tw:justify-between tw:gap-2">
                        <dt class="tw:text-on-surface-variant">{{ __('ga.detail.bank_number') }}</dt>
                        <dd class="tw:m-0 ui-tabular-nums tw:font-bold tw:text-on-surface">{{ $claimBank['account_number'] }}</dd>
                    </div>
                    <div class="tw:flex tw:justify-between tw:gap-2">
                        <dt class="tw:text-on-surface-variant">{{ __('local_invoice.labels.account_name') }}</dt>
                        <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $claimBank['account_holder_name'] }}</dd>
                    </div>
                </dl>
            </x-ui.card>
        </div>
    </div>
</div>

@if($canDecide && (! $makerCheckerBlocked || $canAdminOverride))
    {{-- Native Dialog: Approve Confirmation --}}
    <dialog class="ui-native-dialog ui-density-modal" id="deptHeadApproveModal" aria-labelledby="deptHeadApproveTitle" closedby="any"@if($reopenApproveModal) data-reopen-on-load="true"@endif>
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route('dept-head.approvals.approve', $claim) }}" data-async-submit>
                @csrf
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 id="deptHeadApproveTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('ga.dept_head.modals.approve_title') }}</h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                        <p class="tw:m-0 tw:text-on-surface">
                            {{ __('ga.dept_head.modals.approve_consequence', ['voucher' => $voucherNumber, 'claim' => $claim->claim_number]) }}
                        </p>

                        <dl class="tw:m-0 tw:grid tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3">
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <dt class="tw:text-on-surface-variant">{{ __('ga.labels.employee_payee') }}</dt>
                                <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $claim->employee?->name }} ({{ $departmentName }})</dd>
                            </div>
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <dt class="tw:text-on-surface-variant">{{ __('ga.advance.amount') }}</dt>
                                <dd class="tw:m-0 ui-tabular-nums tw:font-bold tw:text-primary">Rp {{ $regionalFormatter->money($claim->amount, 2) }}</dd>
                            </div>
                            <div class="tw:flex tw:justify-between tw:gap-2">
                                <dt class="tw:text-on-surface-variant">{{ __('ga.verification.bank_destination') }}</dt>
                                <dd class="tw:m-0 ui-tabular-nums tw:text-on-surface">{{ $claimBank['bank_name'] }} · {{ $claimBank['account_number'] }}</dd>
                            </div>
                        </dl>

                        <div>
                            <label for="dh-approve-notes" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.dept_head.modals.approve_notes_label') }}</label>
                            <textarea
                                id="dh-approve-notes"
                                name="notes"
                                rows="2"
                                maxlength="1000"
                                class="ui-textarea"
                                placeholder="{{ __('ga.dept_head.modals.approve_notes_placeholder') }}"
                            >{{ $reopenApproveModal ? old('notes') : '' }}</textarea>
                        </div>

                        @if($canAdminOverride)
                            <div>
                                <label for="dh-approve-override" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('ga.dept_head.modals.override_reason_label') }}
                                    <span class="tw:text-error" aria-hidden="true">*</span>
                                </label>
                                <textarea
                                    id="dh-approve-override"
                                    name="override_reason"
                                    rows="2"
                                    maxlength="1000"
                                    required
                                    class="ui-textarea"
                                    placeholder="{{ __('ga.dept_head.modals.override_reason_placeholder') }}"
                                >{{ $reopenApproveModal ? old('override_reason') : '' }}</textarea>
                            </div>
                        @endif
                    </div>
                    <div class="modal-footer tw:gap-2">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                            {{ __('ga.dept_head.actions.cancel') }}
                        </x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-slot:leading><x-ui.icon name="check-circle" size="sm" /></x-slot:leading>
                            {{ __('ga.dept_head.actions.confirm_approve') }}
                        </x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Native Dialog: Reject & Void Confirmation --}}
    <dialog class="ui-native-dialog ui-density-modal" id="deptHeadRejectModal" aria-labelledby="deptHeadRejectTitle" closedby="any"@if($reopenRejectModal) data-reopen-on-load="true"@endif>
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ route('dept-head.approvals.reject', $claim) }}" data-async-submit>
                @csrf
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 id="deptHeadRejectTitle" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('ga.dept_head.modals.reject_title') }}</h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:space-y-4 tw:text-ui-xs">
                        <x-ui.alert tone="error">
                            {{ __('ga.dept_head.modals.reject_consequence', ['claim' => $claim->claim_number, 'voucher' => $voucherNumber]) }}
                        </x-ui.alert>

                        <div>
                            <label for="dh-reject-reason" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('ga.dept_head.modals.reject_reason_label') }}
                                <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                            </label>
                            <textarea
                                id="dh-reject-reason"
                                name="reason"
                                rows="3"
                                maxlength="1000"
                                required
                                class="ui-textarea @error('reason', 'deptHeadReject') is-invalid @enderror"
                                placeholder="{{ __('ga.dept_head.modals.reject_reason_placeholder') }}"
                                aria-describedby="dh-reject-reason-help @error('reason', 'deptHeadReject') dh-reject-reason-error @enderror"
                                @error('reason', 'deptHeadReject') aria-invalid="true" @enderror
                            >{{ $reopenRejectModal ? old('reason') : '' }}</textarea>
                            <p id="dh-reject-reason-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.dept_head.modals.reject_reason_help') }}</p>
                            @error('reason', 'deptHeadReject')
                                <p id="dh-reject-reason-error" class="ui-field-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        @if($canAdminOverride)
                            <div>
                                <label for="dh-reject-override" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('ga.dept_head.modals.override_reason_label') }}
                                    <span class="tw:text-error" aria-hidden="true">*</span>
                                </label>
                                <textarea
                                    id="dh-reject-override"
                                    name="override_reason"
                                    rows="2"
                                    maxlength="1000"
                                    required
                                    class="ui-textarea"
                                    placeholder="{{ __('ga.dept_head.modals.override_reason_placeholder') }}"
                                >{{ $reopenRejectModal ? old('override_reason') : '' }}</textarea>
                            </div>
                        @endif
                    </div>
                    <div class="modal-footer tw:gap-2">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                            {{ __('ga.dept_head.actions.cancel') }}
                        </x-ui.button>
                        <x-ui.button type="submit" variant="danger" size="sm">
                            <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                            {{ __('ga.dept_head.actions.confirm_reject') }}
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
                    const selector = @json($reopenRejectModal ? '#deptHeadRejectModal' : '#deptHeadApproveModal');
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
