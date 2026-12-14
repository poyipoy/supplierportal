@extends('layouts.app')
@section('title', __('finance.drp_ui.detail_title', ['number' => $batch->batch_number]))
@section('page-title', __('finance.drp.payment_plan_detail'))

@section('content')
@php
    $isPartiallyPaid = $batch->status === \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID;
    $isDraft = $batch->status === \App\Models\PaymentBatch::STATUS_DRAFT;
    $isSupplierBatch = $batch->batch_type === \App\Models\PaymentBatch::TYPE_SUPPLIER;
    $isGaBatch = $batch->batch_type === \App\Models\PaymentBatch::TYPE_GA;
    $canExportTransfer = ! $isDraft
        && in_array($batch->batch_type, \App\Services\Payment\PaymentTransferGuard::ELIGIBLE_BATCH_TYPES, true)
        && in_array($batch->status, \App\Services\Payment\PaymentTransferGuard::ELIGIBLE_STATUSES, true);

    $financeDrpLinesLocal = \App\Support\Grid\FinanceDetailLocalGrids::financeDrpBatchLines($batch, $regionalFormatter, request());
    $financeDrpGroupsLocal = \App\Support\Grid\FinanceDetailLocalGrids::financeDrpBatchGroups($batch, $voucherService, $regionalFormatter, request());
    $bottomTabs = [
        ['id' => 'drp-lines', 'label' => __('finance.drp_record.tab_payment_lines'), 'count' => $financeDrpLinesLocal['total']],
        ['id' => 'drp-groups', 'label' => __('finance.drp.group_payee'), 'count' => $financeDrpGroupsLocal['total']],
    ];
@endphp

<x-ui.record-workspace
    id="finance-drp-ws"
    storage-key="finance.drp"
    variant="split"
    :default-ratio="34"
    :min-ratio="22"
    :max-ratio="58"
    :bottom-tabs="$bottomTabs"
    bottom-active="drp-lines"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="finance-drp-menu"
            :title="__('finance.drp_ui.batch_title', ['number' => $batch->batch_number])"
            :description="__('finance.closure.batch_description', ['type' => __('finance.closure.batch_type_'.strtolower($batch->batch_type)), 'date' => $regionalFormatter->timestamp($batch->created_at, 'datetime'), 'name' => $batch->creator?->name ?? __('common.final_copy.system')])"
            :eyebrow="__('finance.drp_ui.engine')"
            :breadcrumbs="[
                __('finance.drp.payment_plan_detail') => null,
                $batch->batch_number => null,
            ]"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)" size="md">
                    {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="$isSupplierBatch ? route('finance.drp.supplier') : route('finance.drp.ga')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('local_invoice.form.back_list') }}</span>
                </x-ui.button>
                @if($isSupplierBatch && $batch->status !== \App\Models\PaymentBatch::STATUS_CANCELLED)
                    <x-ui.button
                        :href="route('finance.drp.export', $batch)"
                        variant="outline"
                        size="sm"
                        data-async-export
                        data-export-source-singular="{{ __('exports.sources.batch') }}"
                        data-export-source-plural="{{ __('exports.sources.batches') }}"
                        data-export-source-count="1"
                        data-export-filtered="false"
                        data-export-row-label="{{ __('finance.copy_review.batch_rows') }}"
                        data-export-row-explanation="{{ __('finance.copy_review.batch_rows_help') }}"
                    >
                        <x-ui.icon name="download" size="sm" />
                        <span>{{ __('exports.actions.recap') }}</span>
                    </x-ui.button>
                @endif
                @if($isDraft)
                    <form id="finalizeBatchForm" method="POST" action="{{ route('finance.drp.finalize', $batch) }}" class="tw:inline">
                        @csrf
                        <x-ui.button type="button" id="btnFinalizeBatch" variant="primary" size="sm">
                            <x-ui.icon name="lock" size="sm" />
                            <span>{{ __('finance.drp.finalize') }}</span>
                        </x-ui.button>
                    </form>
                @elseif($canExportTransfer)
                    <x-ui.button
                        type="button"
                        id="btnExportTransferSingle"
                        variant="primary"
                        size="sm"
                    >
                        <x-ui.icon name="file-spreadsheet" size="sm" />
                        <span>{{ __('exports.actions.transfer') }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
            <x-slot:references>
                <x-ui.grid-command-item
                    icon="git-branch"
                    data-smart-panel-trigger
                    data-entity-type="payment-batch"
                    :data-entity-hash="$batch->hashid"
                    :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'payment-batch', 'hash' => $batch->hashid])"
                >{{ __('smart_panel.trigger') }}</x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:menu>
                @if($isDraft)
                    <x-ui.grid-command-item icon="x-circle" modal="#cancelBatchModal">{{ __('finance.drp.cancel') }}…</x-ui.grid-command-item>
                @endif
            </x-slot:menu>
        </x-ui.page-header>

        {{-- Centralized payment callout: vouchers are issued per invoice, settlement lives in DRP Paid. --}}
        @if(in_array($batch->status, [\App\Models\PaymentBatch::STATUS_FINALIZED, \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID]))
            @php
                $unvoucheredCount = $batch->unvoucheredSupplierItemsCount();
            @endphp
            @if($unvoucheredCount > 0)
                <x-ui.alert tone="warning" :band="true">
                    {{ __('finance.drp_ui.missing_vouchers_help', ['count' => $unvoucheredCount]) }}
                </x-ui.alert>
            @else
                <x-ui.alert tone="info" :band="true">
                    <span class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
                        <span>{{ __('finance.drp_ui.vouchers_ready', ['menu' => __('navigation.drp_paid')]) }}</span>
                        <x-ui.button :href="route('finance.drp.paid.index', ['q' => $batch->batch_number])" size="sm" variant="primary">
                            <x-ui.icon name="external-link" size="sm" /> {{ __('finance.drp.open_paid') }}
                        </x-ui.button>
                    </span>
                </x-ui.alert>
            @endif
        @endif
    </x-slot:header>

    {{-- Top pane: the batch's own fields (General | Control). --}}
    <x-ui.record-columns :count="2">
        <x-ui.record-fields :title="__('common.record_workspace.group_general')">
            <x-ui.record-field :label="__('finance.drp_surface.batch_number')" :value="$batch->batch_number" :numeric="true" />
            <x-ui.record-field :label="__('finance.drp.batch_type')" :value="__('finance.closure.batch_type_'.strtolower($batch->batch_type))" />
            <x-ui.record-field :label="__('common.record_workspace.created')" :value="$regionalFormatter->timestamp($batch->created_at, 'datetime')" :numeric="true" />
            <x-ui.record-field :label="__('finance.drp_record.created_by')" :value="$batch->creator?->name ?? __('common.final_copy.system')" />
            @if($batch->finalized_at)
                <x-ui.record-field :label="__('finance.drp_record.finalized_at')" :value="$regionalFormatter->timestamp($batch->finalized_at, 'datetime')" :numeric="true" />
                <x-ui.record-field :label="__('finance.drp_record.finalized_by')" :value="$batch->finalizer?->name" />
            @endif
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('finance.drp.batch_status')">
                <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)" size="sm">
                    {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                </x-ui.status-chip>
            </x-ui.record-field>
            <x-ui.record-field :label="__('finance.drp.total_gross')" :value="'Rp '.$regionalFormatter->money($batch->total_subtotal, 0)" :numeric="true" />
            <x-ui.record-field :label="__('finance.drp.total_bank_fee')" :value="'Rp '.$regionalFormatter->money($batch->total_bank_fee, 0)" :numeric="true" />
            <x-ui.record-field :label="__('finance.drp.total_net')" :value="'Rp '.$regionalFormatter->money($batch->total_net_amount, 0)" :numeric="true" />
            @if($isPartiallyPaid)
                <x-ui.record-field :label="__('local_invoice.labels.paid')" :value="'Rp '.$regionalFormatter->money($batch->actual_paid_amount, 0)" :numeric="true" />
                <x-ui.record-field :label="__('local_invoice.labels.remaining')" :value="'Rp '.$regionalFormatter->money($batch->remaining_amount, 0)" :numeric="true" />
            @endif
        </x-ui.record-fields>
    </x-ui.record-columns>

    <x-slot:bottom>
        <x-ui.record-pane id="drp-lines" :active="true" :fill="true">
            <x-ui.ag-grid
                id="financeDrpLinesGrid"
                variant="detail"
                mode="local"
                drill-action="detail"
                height="var(--ui-record-grid-height, 24rem)"
                :columns="$financeDrpLinesLocal['columns']"
                :initial-rows="$financeDrpLinesLocal['rows']"
                :local-total="$financeDrpLinesLocal['total']"
                :local-truncated="$financeDrpLinesLocal['truncated']"
                :aria-label="__('finance.drp_record.tab_payment_lines')"
                :qbe-open="false"
                data-finance-drp-grid
            />
        </x-ui.record-pane>

        <x-ui.record-pane id="drp-groups" :fill="true">
            <x-ui.ag-grid
                id="financeDrpGroupsGrid"
                variant="detail"
                mode="local"
                height="var(--ui-record-grid-height, 24rem)"
                :columns="$financeDrpGroupsLocal['columns']"
                :initial-rows="$financeDrpGroupsLocal['rows']"
                :local-total="$financeDrpGroupsLocal['total']"
                :local-truncated="$financeDrpGroupsLocal['truncated']"
                :aria-label="__('finance.drp.group_payee')"
                :qbe-open="false"
                data-finance-drp-grid
            />
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

@foreach($batch->groups as $group)
    @if($isDraft)
        @foreach($group->items as $item)
            <dialog class="ui-native-dialog" id="removeItemModal-{{ $item->id }}" aria-labelledby="removeItemModalTitle-{{ $item->id }}" closedby="any">
                <div class="modal-dialog">
                    <form method="POST" action="{{ route('finance.drp.remove-item', $item) }}">
                        @csrf
                        <div class="modal-content">
                            <div class="modal-header">
                                <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="removeItemModalTitle-{{ $item->id }}">{{ __('finance.drp_ui.remove_title') }}</h2>
                                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                            </div>
                            <div class="modal-body">
                                <p class="tw:text-ui-xs tw:text-on-surface-variant">
                                    {{ __('finance.drp_ui.remove_help', ['reference' => $item->item_reference]) }}
                                </p>
                                <div class="tw:mb-3">
                                    <label for="remove-reason-{{ $item->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp_ui.remove_reason') }} <span class="tw:text-error">*</span></label>
                                    <textarea id="remove-reason-{{ $item->id }}" name="reason" class="ui-textarea" rows="2" required placeholder="{{ __('finance.drp_ui.remove_example') }}"></textarea>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                                <x-ui.button type="submit" variant="danger" size="sm">{{ __('finance.drp_ui.remove') }}</x-ui.button>
                            </div>
                        </div>
                    </form>
                </div>
            </dialog>
        @endforeach
    @endif

    @if($isGaBatch)
        <dialog class="ui-native-dialog" id="voucherModal-{{ $group->id }}" aria-labelledby="voucherModalTitle-{{ $group->id }}" closedby="any">
            <div class="modal-dialog">
                <form method="POST" action="{{ route('finance.drp.assign-voucher', $group) }}">
                    @csrf
                    <div class="modal-content">
                        <div class="modal-header">
                            <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="voucherModalTitle-{{ $group->id }}">{{ __('finance.drp_ui.voucher_issue') }}</h2>
                            <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                        </div>
                        <div class="modal-body">
                            <div class="tw:mb-3">
                                <label for="voucher_number_{{ $group->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp_ui.voucher_number') }} <span class="tw:text-error">*</span></label>
                                <input id="voucher_number_{{ $group->id }}" type="text" name="voucher_number" class="ui-input ui-input--sm" value="{{ $group->voucher_number ?? 'VC/'.now()->format('ym').'/'.str_pad($group->id, 4, '0', STR_PAD_LEFT) }}" required>
                            </div>
                            <div class="tw:mb-3">
                                <label for="voucher_date_{{ $group->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.voucher.date') }} <span class="tw:text-error">*</span></label>
                                <x-ui.date-picker
                                    id="voucher_date_{{ $group->id }}"
                                    name="voucher_date"
                                    :value="$group->voucher_date?->format('Y-m-d') ?? now()->format('Y-m-d')"
                                    required
                                />
                            </div>
                        </div>
                        <div class="modal-footer">
                            <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.close') }}</x-ui.button>
                            <x-ui.button type="submit" variant="primary" size="sm">{{ __('finance.voucher.save') }}</x-ui.button>
                        </div>
                    </div>
                </form>
            </div>
        </dialog>
    @endif

    @if($isDraft && $isSupplierBatch)
        <dialog class="ui-native-dialog" id="feeModal-{{ $group->id }}" aria-labelledby="feeModalTitle-{{ $group->id }}" closedby="any">
            <div class="modal-dialog">
                <form method="POST" action="{{ route('finance.drp.override-fee', $group) }}">
                    @csrf
                    <div class="modal-content">
                        <div class="modal-header">
                            <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="feeModalTitle-{{ $group->id }}">{{ __('finance.drp_ui.fee_adjustment') }}</h2>
                            <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                        </div>
                        <div class="modal-body">
                            <div class="tw:mb-3">
                                <label for="fee-value-{{ $group->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp_ui.fee_value') }} <span class="tw:text-error">*</span></label>
                                <input id="fee-value-{{ $group->id }}" type="number" step="0.01" name="bank_fee" class="ui-input ui-input--sm" value="{{ $group->bank_fee }}" required>
                            </div>
                            <div class="tw:mb-3">
                                <label for="fee-reason-{{ $group->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.payment.actual_reason') }} <span class="tw:text-error">*</span></label>
                                <textarea id="fee-reason-{{ $group->id }}" name="reason" class="ui-textarea" rows="2" required placeholder="{{ __('finance.drp_surface.fee_example') }}"></textarea>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                            <x-ui.button type="submit" variant="primary" size="sm">{{ __('finance.payment.save_fee') }}</x-ui.button>
                        </div>
                    </div>
                </form>
            </div>
        </dialog>
    @endif
@endforeach

{{-- Cancel Batch Modal --}}
@if($isDraft)
    <dialog class="ui-native-dialog" id="cancelBatchModal" aria-labelledby="cancelBatchModalTitle" closedby="any">
        <div class="modal-dialog">
            <form method="POST" action="{{ route('finance.drp.cancel', $batch) }}">
                @csrf
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title tw:text-ui-lg tw:font-bold tw:text-error" id="cancelBatchModalTitle">{{ __('finance.drp.cancel_full') }}</h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <p class="tw:text-ui-xs tw:text-on-surface-variant">
                            {{ __('finance.drp_ui.cancel_help', ['number' => $batch->batch_number]) }}
                        </p>
                        <div class="tw:mb-3">
                            <label for="cancel-batch-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('finance.drp.cancel_reason') }} <span class="tw:text-error">*</span></label>
                            <textarea id="cancel-batch-reason" name="reason" class="ui-textarea" rows="3" required placeholder="{{ __('finance.drp_ui.cancel_example') }}"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="danger" size="sm">{{ __('finance.drp_ui.cancel_yes') }}</x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </dialog>
@endif
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const btnFinalize = document.getElementById('btnFinalizeBatch');
    const formFinalize = document.getElementById('finalizeBatchForm');

    if (btnFinalize && formFinalize) {
        btnFinalize.addEventListener('click', function (e) {
            e.preventDefault();

            const title = @js(__('finance.drp_ui.finalize_title'));
            const text = @js(__('finance.drp_ui.finalize_help'));
            const confirmText = @js(__('finance.drp_ui.finalize_yes'));
            const cancelText = @js(__('local_invoice.actions.cancel'));

            const proceedSubmit = () => {
                if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
                    window.AdasiButton.startLoading(btnFinalize, { text: @js(__('finance.drp_ui.finalizing')) });
                } else {
                    btnFinalize.disabled = true;
                    btnFinalize.classList.add('disabled', 'tw:opacity-75');
                    btnFinalize.innerHTML = '<span class="ui-spinner tw:mr-1.5" aria-hidden="true"></span><span></span>';
                    btnFinalize.lastElementChild.textContent = @js(__('finance.drp_ui.finalizing'));
                }
                formFinalize.submit();
            };

            if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                window.AdasiAlert.confirm({
                    title: title,
                    text: text,
                    confirmTone: 'primary',
                    confirmText: confirmText,
                    cancelText: cancelText,
                    type: 'warning',
                }).then((result) => {
                    if (result.isConfirmed) {
                        proceedSubmit();
                    }
                });
            } else if (confirm(`${title}\n\n${text}`)) {
                proceedSubmit();
            }
        });
    }

    const btnExportTransferSingle = document.getElementById('btnExportTransferSingle');
    if (btnExportTransferSingle) {
        btnExportTransferSingle.addEventListener('click', function () {
            const doExport = () => {
                btnExportTransferSingle.disabled = true;

                fetch("{{ route('finance.drp.export-transfer') }}", {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '{{ csrf_token() }}',
                    },
                    body: JSON.stringify({ batch_ids: ['{{ $batch->hash }}'] }),
                })
                .then(res => {
                    if (!res.ok) return res.json().then(e => { throw e; });
                    return res.json();
                })
                .then(data => {
                    if (window.AdasiToast && typeof window.AdasiToast.success === 'function') {
                        AdasiToast.success(data.message || @js(__('finance.drp_ui.export_started')));
                    }

                    if (data.status_url) {
                        let attempts = 0;
                        const poll = () => {
                            attempts++;
                            if (attempts > 120) return;
                            fetch(data.status_url, { headers: { 'Accept': 'application/json' } })
                                .then(r => r.json())
                                .then(job => {
                                    if (job.status === 'completed' && job.download_url) {
                                        if (window.AdasiToast && typeof window.AdasiToast.success === 'function') {
                                            AdasiToast.success(@js(__('finance.drp_ui.export_finished')));
                                        }
                                        const a = document.createElement('a');
                                        a.href = job.download_url;
                                        a.download = job.file_name || 'DRP_TRANSFER.xlsx';
                                        document.body.appendChild(a);
                                        a.click();
                                        a.remove();
                                        btnExportTransferSingle.disabled = false;
                                    } else if (job.status === 'failed') {
                                        if (window.AdasiToast && typeof window.AdasiToast.error === 'function') {
                                            AdasiToast.error(job.message || @js(__('finance.drp_ui.export_failed')));
                                        }
                                        btnExportTransferSingle.disabled = false;
                                    } else if (job.status === 'queued' || job.status === 'processing') {
                                        setTimeout(poll, 1500);
                                    }
                                })
                                .catch(() => { btnExportTransferSingle.disabled = false; });
                        };
                        setTimeout(poll, 1500);
                    } else {
                        btnExportTransferSingle.disabled = false;
                    }
                })
                .catch(err => {
                    const msg = err.message || err.error || @js(__('finance.drp_ui.transfer_error'));
                    if (window.AdasiToast && typeof window.AdasiToast.error === 'function') {
                        AdasiToast.error(msg);
                    } else {
                        alert(msg);
                    }
                    btnExportTransferSingle.disabled = false;
                });
            };

            const confirmMsg = @js(__('finance.drp_ui.transfer_confirm', ['number' => $batch->batch_number]));
            if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                AdasiAlert.confirm({
                    title: @js(__('finance.drp_ui.transfer_title')),
                    text: confirmMsg,
                    message: confirmMsg,
                    confirmText: @js(__('finance.drp_ui.export_yes')),
                    cancelText: @js(__('local_invoice.actions.cancel')),
                }).then(result => {
                    if (result === true || Boolean(result?.isConfirmed)) doExport();
                });
            } else if (confirm(confirmMsg)) {
                doExport();
            }
        });
    }

    document.querySelectorAll('[data-finance-drp-grid]').forEach((gridEl) => {
        gridEl.addEventListener('adasi:ag-grid:action', (event) => {
            const detail = event.detail || {};
            const key = detail.action?.key;
            const meta = detail.rowData?.meta || {};
            if (key === 'remove_item' && meta.item_id) {
                event.preventDefault();
                const modalEl = document.getElementById('removeItemModal-' + meta.item_id);
                if (modalEl) {
                    window.AdasiModal?.getOrCreateInstance?.(modalEl)?.show(detail.triggerEl || null);
                }
                return;
            }
            if (key === 'assign_voucher' && meta.group_id) {
                event.preventDefault();
                const modalEl = document.getElementById('voucherModal-' + meta.group_id);
                if (modalEl) {
                    window.AdasiModal?.getOrCreateInstance?.(modalEl)?.show(detail.triggerEl || null);
                }
                return;
            }
            if (key === 'override_fee' && meta.group_id) {
                event.preventDefault();
                const modalEl = document.getElementById('feeModal-' + meta.group_id);
                if (modalEl) {
                    window.AdasiModal?.getOrCreateInstance?.(modalEl)?.show(detail.triggerEl || null);
                }
                return;
            }
            if (key === 'create_voucher' && (meta.generate_voucher_url || detail.action?.url)) {
                event.preventDefault();
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = meta.generate_voucher_url || detail.action.url;
                form.hidden = true;
                const addField = (name, value) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = name;
                    input.value = value;
                    form.appendChild(input);
                };
                addField('_token', document.querySelector('meta[name="csrf-token"]')?.content || '');
                addField('voucher_date', @js(now()->format('Y-m-d')));
                addField('payment_method', 'BANK');
                document.body.appendChild(form);
                if (window.AdasiButton?.submitForm) {
                    window.AdasiButton.submitForm(form);
                } else {
                    form.submit();
                }
            }
        });
    });
});
</script>
@endpush
