@extends('layouts.app')
@section('title', __('finance.closure.ga_title', ['audience' => 'Finance AP']))
@section('page-title', __('finance.drp.ga_heading'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('finance.drp.general_affairs')"
        :description="__('finance.drp_surface.ga_help')"
        :eyebrow="__('finance.labels.finance_ap')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('finance.dashboard')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('common.labels_review.dashboard') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.payment-vouchers.index', ['tab' => 'claims'])" variant="outline" size="sm">
                <x-ui.icon name="receipt" size="sm" />
                <span>{{ __('navigation.payment_vouchers') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.drp.supplier')" variant="outline" size="sm">
                <x-ui.icon name="wallet" size="sm" />
                <span>{{ __('finance.drp.open_supplier') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.drp.paid.index')" variant="outline" size="sm">
                <x-ui.icon name="badge-check" size="sm" />
                <span>{{ __('navigation.drp_paid') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.alert tone="info" :title="__('finance.drp_surface.ga_workflow')">
        {{ __('common.final_copy.ga_workflow', ['amount' => 'Rp 0']) }}
    </x-ui.alert>

    <x-ui.card :title="__('finance.candidates.create_ga')" :description="__('finance.candidates.ga_help')">
        @php
            $gaCandidateResetUrl = route('finance.drp.ga');
            $gaCandidateRemoveUrl = static function (array $dropKeys) use ($gaCandidateResetUrl): string {
                $query = request()->query();
                foreach ($dropKeys as $key) {
                    unset($query[$key]);
                }

                return $query === [] ? $gaCandidateResetUrl : $gaCandidateResetUrl.'?'.http_build_query($query);
            };

            $gaCandidateChips = [];
            if (request()->filled('q')) {
                $gaCandidateChips[] = [
                    'key' => 'q',
                    'label' => __('local_invoice.actions.search'),
                    'value' => (string) request('q'),
                    'removeUrl' => $gaCandidateRemoveUrl(['q']),
                ];
            }
            if (request()->filled('claim_type')) {
                $gaCandidateChips[] = [
                    'key' => 'claim_type',
                    'label' => __('ga.labels.claim_type'),
                    'value' => \App\Models\GaClaim::claimTypeLabel((string) request('claim_type')),
                    'removeUrl' => $gaCandidateRemoveUrl(['claim_type']),
                ];
            }
        @endphp

        <x-ui.filter-bar
            id="drpGaCandidateFilterForm"
            :action="$gaCandidateResetUrl"
            variant="embedded"
            :has-active-filters="count($gaCandidateChips) > 0"
            :reset-url="$gaCandidateResetUrl"
            :reset-label="__('finance.candidates.reset')"
            :submit-label="__('common.labels_review.filter')"
        >
            <x-slot:search>
                <label for="ga-candidate-search" class="tw:sr-only">{{ __('local_invoice.actions.search') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    id="ga-candidate-search"
                    type="search"
                    name="q"
                    value="{{ request('q') }}"
                    placeholder="{{ __('finance.candidates.search_ga') }}"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                    maxlength="100"
                    autocomplete="off"
                >
            </x-slot:search>

            <x-slot:filters>
                <label for="ga-candidate-type" class="tw:sr-only">{{ __('ga.labels.claim_type') }}</label>
                <select id="ga-candidate-type" name="claim_type" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-48">
                    <option value="">{{ __('finance.candidates.all_types') }}</option>
                    @foreach(\App\Models\GaClaim::CLAIM_TYPES as $type)
                        <option value="{{ $type }}" @selected(request('claim_type') === $type)>{{ \App\Models\GaClaim::claimTypeLabel($type) }}</option>
                    @endforeach
                </select>
            </x-slot:filters>

            <x-slot:chips>
                <x-ui.filter-chips :items="$gaCandidateChips" :clear-url="$gaCandidateResetUrl" />
            </x-slot:chips>
        </x-ui.filter-bar>

        <form method="POST" action="{{ route('finance.drp.ga.create') }}">
            @csrf
            <div class="ui-table-responsive">
                <table class="ui-table ui-table--hover tw:align-middle tw:text-ui-sm tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col" class="tw:w-10">
                                <input
                                    type="checkbox"
                                    class="ui-check"
                                    id="selectAllClaimCandidates"
                                    aria-label="{{ __('common.actions.choose') }}"
                                >
                            </th>
                            <th scope="col">{{ __('finance.drp.payee_account') }}</th>
                            <th scope="col">{{ __('ga.review.claim_number') }}</th>
                            <th scope="col">{{ __('ga.labels.claim_type') }}</th>
                            <th scope="col">{{ __('finance.candidates.verification_date') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('finance.drp.total_amount_rp') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($eligibleClaims as $claim)
                            @php $claimBank = $claim->resolvedBankDetails(); @endphp
                            <tr>
                                <td>
                                    <input
                                        type="checkbox"
                                        class="ui-check claim-candidate-checkbox"
                                        name="claim_ids[]"
                                        value="{{ $claim->id }}"
                                        aria-label="{{ __('finance.candidates.select_claim', ['number' => $claim->claim_number]) }}"
                                    >
                                </td>
                                <td>
                                    <strong class="tw:text-on-surface">{{ $claim->employee->name }}</strong>
                                    @if($claim->employee->department)
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant"> · {{ $claim->employee->department }}</span>
                                    @endif
                                    <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">
                                        {{ __('finance.drp_ui.bank_details', ['bank' => $claimBank['bank_name'], 'account' => $claimBank['account_number'], 'holder' => $claimBank['account_holder_name']]) }}
                                        @if(! empty($claimBank['label']))
                                            <span class="tw:ms-1 tw:inline-flex tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:bg-surface-container tw:border tw:border-outline-variant tw:text-on-surface">{{ $claimBank['label'] }}</span>
                                        @endif
                                    </span>
                                </td>
                                <td>
                                    <strong class="ui-tabular-nums tw:text-on-surface">{{ $claim->claim_number }}</strong>
                                    @if($claim->paymentVoucher)
                                        <span class="tw:block tw:text-ui-xs ui-tabular-nums tw:text-primary tw:font-semibold">
                                            {{ $claim->paymentVoucher->voucher_number }}
                                        </span>
                                    @endif
                                </td>
                                <td>{{ $claim->typeDisplay() }}</td>
                                <td>@bizdt($claim->ready_to_pay_at)</td>
                                <td class="tw:text-end ui-tabular-nums tw:font-semibold">Rp {{ $regionalFormatter->number(number_format($claim->amount, 0, ',', '.'), 'indonesian') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="tw:text-center tw:py-8 tw:text-on-surface-variant">{{ __('finance.candidates.empty_ga') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $eligibleClaims->links('pagination::tailwind', ['label' => __('pagination.labels.candidates')]) }}
            @if($eligibleClaims->isNotEmpty())
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3 tw:mt-3">
                    <input type="text" name="notes" class="ui-input ui-input--sm" maxlength="1000" aria-label="{{ __('common.final_review.batch_notes') }}" placeholder="{{ __('common.final_review.batch_notes') }}">
                    <x-ui.button type="submit" size="sm">{{ __('finance.candidates.create_ga') }}</x-ui.button>
                </div>
            @endif
        </form>
    </x-ui.card>

    <x-ui.data-table
        :title="__('finance.drp.ga_list')"
        :description="__('finance.drp.ga_submissions')"
    >
        <x-slot:toolbar>
            <x-ui.button
                type="button"
                variant="primary"
                size="sm"
                id="btnExportTransferClaim"
                disabled
                :title="__('finance.drp_surface.choose_claim_batch')"
            >
                <x-ui.icon name="download" size="sm" />
                <span>{{ __('exports.actions.transfer') }}</span>
                <span id="exportTransferCountClaim" class="tw:hidden tw:ms-1.5 tw:inline-flex tw:items-center tw:justify-center tw:rounded-full tw:bg-primary-foreground/15 tw:text-primary-foreground tw:text-ui-xs tw:font-bold tw:px-1.5 tw:py-0.5 ui-tabular-nums"></span>
            </x-ui.button>
        </x-slot:toolbar>

        <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
            <thead>
                <tr>
                    <th scope="col" class="tw:w-10">
                        <input
                            type="checkbox"
                            class="ui-check"
                            id="selectAllClaimBatches"
                            title="{{ __('finance.drp_surface.all_claim_batches') }}"
                            aria-label="{{ __('finance.drp_surface.all_claim_batches') }}"
                        >
                    </th>
                    <th scope="col">{{ __('finance.drp_surface.batch_number') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.date') }}</th>
                    <th scope="col">{{ __('ga.labels.active_employees') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('finance.drp.total_amount_rp') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.status') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($batches as $batch)
                    @php
                        $canExportTransfer = in_array($batch->status, \App\Services\Payment\PaymentTransferGuard::ELIGIBLE_STATUSES, true);
                    @endphp
                    <tr>
                        <td>
                            @if($canExportTransfer)
                                <input
                                    type="checkbox"
                                    class="ui-check claim-batch-checkbox"
                                    value="{{ $batch->hash }}"
                                    data-batch-number="{{ $batch->batch_number }}"
                                    aria-label="{{ __('finance.drp_surface.select_batch_export', ['number' => $batch->batch_number]) }}"
                                >
                            @else
                                <input
                                    type="checkbox"
                                    class="ui-check tw:opacity-40 tw:cursor-not-allowed"
                                    disabled
                                    title="{{ __('finance.paid_ui.finalize_required') }}"
                                    aria-label="{{ __('finance.drp_surface.finalize_before_export', ['number' => $batch->batch_number]) }}"
                                >
                            @endif
                        </td>
                        <td>
                            <a href="{{ route('finance.drp.show', $batch) }}" class="ui-tabular-nums tw:font-bold tw:text-primary tw:no-underline tw:hover:underline">
                                {{ $batch->batch_number }}
                            </a>
                            @if($batch->transfer_exported_at)
                                <span class="tw:block tw:text-ui-xs tw:text-success">{{ __('finance.drp_surface.transfer_exported_badge') }}</span>
                            @endif
                        </td>
                        <td>{{ $regionalFormatter->date($batch->created_at, 'human') }}</td>
                        <td>{{ trans_choice('common.final_copy.employee_count', $batch->groups_count) }}</td>
                        <td class="tw:text-end ui-tabular-nums tw:font-semibold tw:text-primary">
                            Rp {{ $regionalFormatter->money($batch->total_subtotal, 0) }}
                        </td>
                        <td>
                            <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)">
                                {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                            </x-ui.status-chip>
                        </td>
                        <td class="tw:text-end">
                            <x-ui.row-action
                                :href="route('finance.drp.show', $batch)"
                                :label="__('finance.drp.review_pay')"
                                :context="$batch->batch_number"
                            />
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="tw:text-center tw:py-8 tw:text-on-surface-variant tw:text-ui-sm">
                            {{ __('finance.drp.empty_ga_submitted') }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @if($batches->hasPages())
            <x-slot:pagination>
                {{ $batches->links('pagination::tailwind', ['label' => __('pagination.labels.batches')]) }}
            </x-slot:pagination>
        @endif
    </x-ui.data-table>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const selectAllCandidates = document.getElementById('selectAllClaimCandidates');
    const candidateBoxes = () => document.querySelectorAll('.claim-candidate-checkbox');

    function syncCandidateSelectAll() {
        if (!selectAllCandidates) return;
        const boxes = candidateBoxes();
        const checked = document.querySelectorAll('.claim-candidate-checkbox:checked');
        selectAllCandidates.checked = boxes.length > 0 && checked.length === boxes.length;
        selectAllCandidates.indeterminate = checked.length > 0 && checked.length < boxes.length;
    }

    if (selectAllCandidates) {
        selectAllCandidates.addEventListener('change', function () {
            candidateBoxes().forEach(cb => { cb.checked = selectAllCandidates.checked; });
            syncCandidateSelectAll();
        });
    }

    document.addEventListener('change', function (e) {
        if (e.target.classList.contains('claim-candidate-checkbox')) {
            syncCandidateSelectAll();
        }
    });

    const selectAllBatches = document.getElementById('selectAllClaimBatches');
    const batchBoxes = () => document.querySelectorAll('.claim-batch-checkbox');
    const btnExport = document.getElementById('btnExportTransferClaim');
    const countBadge = document.getElementById('exportTransferCountClaim');

    function updateExportButton() {
        if (!btnExport) return;
        const checked = document.querySelectorAll('.claim-batch-checkbox:checked');
        const allBoxes = batchBoxes();
        const count = checked.length;

        btnExport.disabled = count === 0;
        if (countBadge) {
            if (count > 0) {
                countBadge.textContent = String(count);
                countBadge.classList.remove('tw:hidden');
            } else {
                countBadge.classList.add('tw:hidden');
            }
        }
        if (selectAllBatches) {
            selectAllBatches.disabled = allBoxes.length === 0;
            selectAllBatches.checked = allBoxes.length > 0 && count === allBoxes.length;
            selectAllBatches.indeterminate = count > 0 && count < allBoxes.length;
        }
    }

    if (selectAllBatches) {
        selectAllBatches.addEventListener('change', function () {
            batchBoxes().forEach(cb => { cb.checked = selectAllBatches.checked; });
            updateExportButton();
        });
    }

    document.addEventListener('change', function (e) {
        if (e.target.classList.contains('claim-batch-checkbox')) {
            updateExportButton();
        }
    });

    updateExportButton();

    if (btnExport) {
        btnExport.addEventListener('click', function () {
            const selected = document.querySelectorAll('.claim-batch-checkbox:checked');
            if (selected.length === 0) return;

            const batchIds = Array.from(selected).map(cb => cb.value);
            const confirmMsg = @js(__('finance.async_copy.export_confirm')).replace(':count', String(batchIds.length));

            if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                window.AdasiAlert.confirm({
                    title: @js(__('finance.async_copy.export_title')),
                    text: confirmMsg,
                    message: confirmMsg,
                    confirmText: @js(__('finance.async_copy.export_yes')),
                    cancelText: @js(__('finance.async_copy.cancel')),
                }).then(result => {
                    if (result === true || Boolean(result?.isConfirmed)) {
                        dispatchExport(batchIds);
                    }
                });
            } else if (confirm(confirmMsg)) {
                dispatchExport(batchIds);
            }
        });
    }

    function dispatchExport(batchIds) {
        if (btnExport) btnExport.disabled = true;

        fetch("{{ route('finance.drp.export-transfer') }}", {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '{{ csrf_token() }}',
            },
            body: JSON.stringify({ batch_ids: batchIds }),
        })
        .then(response => {
            if (!response.ok) {
                return response.json().then(data => { throw data; });
            }
            return response.json();
        })
        .then(data => {
            if (window.AdasiToast && typeof window.AdasiToast.success === 'function') {
                window.AdasiToast.success(data.message || @js(__('finance.async_copy.dispatched_transfer')));
            }

            try {
                const existing = JSON.parse(localStorage.getItem('adasi:pending-export-jobs:v1') || '[]');
                existing.push({
                    exportJobId: String(data.export_job_id),
                    statusUrl: data.status_url,
                    startedAt: Date.now(),
                    exportsUrl: data.exports_url || null,
                    cancelUrl: data.cancel_url || null,
                    status: 'queued',
                    stage: 'queued',
                    progress: 0,
                    processedRows: 0,
                    totalRows: 0,
                });
                localStorage.setItem('adasi:pending-export-jobs:v1', JSON.stringify(existing.slice(-25)));
            } catch (e) {}

            if (data.status_url) {
                pollExportStatus(data.status_url);
            }

            batchBoxes().forEach(cb => { cb.checked = false; });
            updateExportButton();
        })
        .catch(err => {
            const msg = err?.message || err?.error || @js(__('finance.async_copy.export_error'));
            if (window.AdasiToast && typeof window.AdasiToast.error === 'function') {
                window.AdasiToast.error(msg);
            } else {
                alert(msg);
            }
            updateExportButton();
        });
    }

    function pollExportStatus(statusUrl) {
        let attempts = 0;
        const maxAttempts = 120;

        const check = () => {
            attempts++;
            if (attempts > maxAttempts) return;

            fetch(statusUrl, { headers: { 'Accept': 'application/json' } })
                .then(res => res.json())
                .then(job => {
                    if (job.status === 'completed' && job.download_url) {
                        if (window.AdasiToast && typeof window.AdasiToast.success === 'function') {
                            window.AdasiToast.success(@js(__('finance.drp_ui.export_finished')));
                        }
                        const a = document.createElement('a');
                        a.href = job.download_url;
                        a.download = job.file_name || 'DRP_TRANSFER.xlsx';
                        document.body.appendChild(a);
                        a.click();
                        a.remove();
                    } else if (job.status === 'failed') {
                        if (window.AdasiToast && typeof window.AdasiToast.error === 'function') {
                            window.AdasiToast.error(job.message || @js(__('finance.drp_ui.export_failed')));
                        }
                    } else if (job.status === 'queued' || job.status === 'processing') {
                        setTimeout(check, 1500);
                    }
                })
                .catch(() => {});
        };

        setTimeout(check, 1500);
    }
});
</script>
@endpush
