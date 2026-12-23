@extends('layouts.app')

@section('title', __('claims.titles.detail', ['number' => $claim->purchaseOrder?->po_number ?? $claim->claim_number]))
@section('page-title', __('claims.titles.page', ['number' => $claim->purchaseOrder?->po_number ?? $claim->claim_number]))

@section('content')
@php
    $ngItems = $claim->inspection->items->where('status', 'ng');
    $qcEvidence = $claim->inspection->attachments;
    $isPending = $claim->status === 'pending';
    $hasResponse = ! $isPending;
    $isResolved = $claim->status === 'resolved';

    // Top pane: the claim's own record.
    $topTabs = [['id' => 'claim-record', 'label' => __('claims.copy.adasi_claim_request')]];

    // Bottom pane: satellites. The response (form while pending) opens first.
    $bottomTabs = [['id' => 'claim-response', 'label' => __('claims.record.tab_response'), 'count' => $hasResponse && $claim->attachments ? $claim->attachments->count() : null]];
    $bottomTabs[] = ['id' => 'claim-ng', 'label' => __('claims.copy.defective_items_qc_ng'), 'count' => $ngItems->count()];
    if ($qcEvidence->count() > 0) {
        $bottomTabs[] = ['id' => 'claim-evidence', 'label' => __('claims.copy.qc_evidence_attachments'), 'count' => $qcEvidence->count()];
    }
    $bottomTabs[] = ['id' => 'claim-timeline', 'label' => __('common.record_workspace.tab_timeline')];

    // Timeline: the claim lifecycle as label/value rows with a state.
    $stepState = fn (bool $done, bool $current) => $done
        ? ['tone' => 'success', 'label' => __('common.record_workspace.step_done')]
        : ($current
            ? ['tone' => 'info', 'label' => __('common.record_workspace.step_current')]
            : ['tone' => 'neutral', 'label' => __('common.record_workspace.step_pending')]);
    $timeline = [
        [
            'label' => __('claims.record.step_submitted'),
            'detail' => $regionalFormatter->timestamp($claim->created_at, 'date_full_human'),
            'state' => $stepState(true, false),
        ],
        [
            'label' => __('claims.record.step_response'),
            'detail' => $hasResponse
                ? $regionalFormatter->timestamp($claim->updated_at, 'datetime_comma')
                : __('claims.record.awaiting_response'),
            'state' => $stepState($hasResponse, $isPending),
        ],
        [
            'label' => __('claims.record.step_resolution'),
            'detail' => $isResolved ? __('claims.record.resolved_detail') : __('claims.record.awaiting_resolution'),
            'state' => $stepState($isResolved, $hasResponse && ! $isResolved),
        ],
    ];
@endphp

<x-ui.record-workspace
    id="claim-ws"
    storage-key="supplier.claim"
    :top-tabs="$topTabs"
    top-active="claim-record"
    :bottom-tabs="$bottomTabs"
    bottom-active="claim-response"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="__('claims.titles.page', ['number' => $claim->purchaseOrder?->po_number ?? $claim->claim_number])"
            :eyebrow="__('claims.copy.quality_discrepancy')"
            :description="__('claims.page.response_help', ['po' => $claim->purchaseOrder?->po_number ?? '-'])"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
                __('purchasing.breadcrumbs.material_claims') => route('supplier.claims.index'),
                __('claims.audit_ui.breadcrumb', ['number' => $claim->purchaseOrder?->po_number ?? $claim->claim_number]) => null,
            ]"
            :record-nav="$recordNav ?? null"
            menu-id="supplier-claim-menu"
        >
            <x-slot:status>
                <x-status-badge type="claim" :status="$claim->status" />
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route('supplier.claims.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('claims.copy.back_to_claims') }}</span>
                </x-ui.button>
            </x-slot:actions>
            <x-slot:menu>
                <x-ui.grid-command-item
                    icon="message-square"
                    :href="route('supplier.conversations.index')"
                >{{ __('claims.copy.open_negotiation_chat') }}</x-ui.grid-command-item>
            </x-slot:menu>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: ADASI claim request (General | Control | Text) --}}
    <x-ui.record-pane id="claim-record" :active="true">
        <x-ui.record-columns :count="3" id="claim-info">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('claims.copy.po_number')" :value="$claim->purchaseOrder?->po_number" />
                <x-ui.record-field :label="__('claims.copy.submitted_date')" :value="$regionalFormatter->timestamp($claim->created_at, 'date_full_human')" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('claims.copy.status')">
                    <x-status-badge type="claim" :status="$claim->status" />
                </x-ui.record-field>
                <x-ui.record-field :label="__('claims.copy.response_deadline')" :numeric="true">
                    <span class="tw:inline-flex tw:items-center tw:gap-1 tw:font-bold tw:text-error">
                        <x-ui.icon name="clock" size="sm" />
                        <span>{{ $claim->deadline ? $regionalFormatter->date($claim->deadline, 'full_human') : '-' }}</span>
                    </span>
                </x-ui.record-field>
                @if($hasResponse)
                    <x-ui.record-field :label="__('claims.copy.response_submitted_on')" :value="$regionalFormatter->timestamp($claim->updated_at, 'datetime_comma')" :numeric="true" />
                @endif
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_text')">
                <x-ui.record-field :label="__('claims.copy.problem_description_qc_report')" :wide="true">
                    <span class="tw:whitespace-pre-line">{{ $claim->description }}</span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('claims.copy.expected_resolution_from_adasi')" :wide="true">
                    <span class="tw:whitespace-pre-line">{{ $claim->resolution_expected }}</span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('claims.copy.purchasing_support')" :value="__('claims.copy.if_you_require_clarification_regarding_actual_vs_nominal_dimensional_discrepancies_contact_the_adasi')" :wide="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Supplier response card / form --}}
        <x-ui.record-pane id="claim-response" :active="true">
            @if($isPending)
                <div>
                    <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('claims.copy.supplier_response_and_resolution') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('claims.copy.your_response_is_committed_upon_submission') }}</p>
                </div>
                <form action="{{ route('supplier.claims.respond', $claim) }}" method="POST" enctype="multipart/form-data" data-async-submit id="respondForm" class="tw:grid tw:gap-3.5">
                    @csrf
                    <x-ui.textarea
                        name="supplier_response"
                        :label="__('claims.copy.official_explanation_and_proposed_action')"
                        :rows="4"
                        required
                        :placeholder="__('claims.copy.e_g_root_cause_cutting_line_calibration_drift_corrective_replacement_lot_scheduled_for_dispatch_on_1')"
                    />
                    <x-ui.input
                        type="file"
                        name="attachments[]"
                        :label="__('claims.copy.supporting_evidence_official_letter_optional')"
                        multiple
                        accept=".jpg,.jpeg,.png,.pdf,.doc,.docx,.xls,.xlsx"
                        :helper="__('claims.copy.official_correspondence_replacement_tracking_or_test_analysis_max_10mb_per_file')"
                        :error="$errors->first('attachments.*')"
                    />

                    <div class="tw:flex tw:justify-end tw:pt-2 tw:border-t tw:border-outline-variant">
                        <x-ui.button type="button" id="btnSubmitRespond">
                            <x-ui.icon name="send" size="sm" />
                            <span>{{ __('claims.copy.submit_official_response') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            @else
                <x-ui.record-fields :title="__('claims.copy.supplier_response_and_resolution')">
                    <x-ui.record-field :label="__('claims.copy.response_submitted_on')" :value="$regionalFormatter->timestamp($claim->updated_at, 'datetime_comma')" :numeric="true" />
                    <x-ui.record-field :label="__('claims.record.tab_response')" :wide="true">
                        <span class="tw:whitespace-pre-line">{{ $claim->supplier_response }}</span>
                    </x-ui.record-field>
                </x-ui.record-fields>

                @if($claim->attachments && $claim->attachments->count() > 0)
                    <div>
                        <h2 class="tw:m-0 tw:mb-2 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('claims.copy.attached_supplier_documents') }}</h2>
                        <div class="tw:grid tw:grid-cols-2 tw:sm:grid-cols-3 tw:gap-2">
                            @foreach($claim->attachments as $att)
                                @php
                                    $isImage = str_starts_with($att->file_type ?? '', 'image/') || preg_match('/\.(jpe?g|png|webp|gif|bmp|svg)$/i', $att->file_name);
                                @endphp
                                <a href="{{ route('attachments.show', $att) }}" {{ $isImage ? '' : 'data-pdf-preview' }} class="{{ $isImage ? 'image-preview-trigger ' : '' }}tw:flex tw:items-center tw:gap-2 tw:p-2 tw:no-underline tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:hover:bg-surface-low tw:transition-colors" title="{{ $att->file_name }}">
                                    <x-ui.icon :name="$isImage ? 'image' : 'file-text'" size="sm" class="tw:text-primary tw:shrink-0" />
                                    <span class="tw:text-ui-xs tw:text-on-surface tw:truncate">{{ $att->file_name }}</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endif
        </x-ui.record-pane>

        {{-- QC reference NG items --}}
        <x-ui.record-pane id="claim-ng">
            @if($ngItems->isEmpty())
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('claims.record.no_ng_items') }}</p>
            @else
                <div class="ui-table-responsive">
                    <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('claims.record.col_material') }}</th>
                                <th scope="col">{{ __('claims.record.col_notes') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($ngItems as $item)
                                <tr>
                                    <td class="tw:font-semibold ui-col-data-name">{{ $item->prItem->material_name }}</td>
                                    <td class="tw:text-error">{{ $item->notes ?: '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.record-pane>

        {{-- QC photographic evidence --}}
        @if($qcEvidence->count() > 0)
            <x-ui.record-pane id="claim-evidence">
                <div class="tw:grid tw:grid-cols-2 tw:sm:grid-cols-3 tw:md:grid-cols-4 tw:gap-2">
                    @foreach($qcEvidence as $att)
                        <a href="{{ route('attachments.show', $att) }}" class="tw:block tw:h-24 tw:overflow-hidden tw:rounded-ui-sm tw:border tw:border-outline-variant tw:transition-opacity tw:hover:opacity-90 image-preview-trigger" title="{{ $att->file_name }}">
                            <img src="{{ route('attachments.show', $att) }}" alt="{{ __('claims.copy.qc_evidence_thumbnail_alt', ['file' => $att->file_name]) }}" width="128" height="96" loading="lazy" decoding="async" class="tw:w-full tw:h-full tw:object-cover">
                        </a>
                    @endforeach
                </div>
            </x-ui.record-pane>
        @endif

        {{-- Timeline: claim lifecycle --}}
        <x-ui.record-pane id="claim-timeline">
            <x-ui.record-fields :title="__('common.record_workspace.tab_timeline')">
                @foreach($timeline as $step)
                    <x-ui.record-field :label="$step['label']">
                        <x-ui.status-chip :tone="$step['state']['tone']" size="sm">{{ $step['state']['label'] }}</x-ui.status-chip>
                        <span class="tw:ms-2 tw:font-normal tw:text-on-surface-variant ui-tabular-nums">{{ $step['detail'] }}</span>
                    </x-ui.record-field>
                @endforeach
            </x-ui.record-fields>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection

@push('scripts')
<script>
    (function() {
        function bootSupplierClaimShow() {
            const btn = document.getElementById('btnSubmitRespond');
            if (!btn) return;

            btn.addEventListener('click', () => {
                const form = document.getElementById('respondForm');
                if (!form) return;
                if (!form.checkValidity()) {
                    form.reportValidity();
                    return;
                }

                AdasiAlert.confirm({
                    title: @json(__('claims.copy.send_official_response')),
                    text: @json(__('claims.copy.ensure_your_response_and_proposed_resolution_are_accurate_responses_cannot_be_modified_once_sent')),
                    type: 'warning',
                    confirmText: @json(__('claims.copy.yes_submit_response')),
                    cancelText: @json(__('claims.copy.cancel'))
                }).then((result) => {
                    if (result.isConfirmed) {
                        window.AdasiButton?.startLoading(btn);
                        if (window.AdasiAsyncForm?.submit) window.AdasiAsyncForm.submit(form, btn);
                        else form.requestSubmit();
                    }
                });
            });
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', bootSupplierClaimShow);
        } else {
            bootSupplierClaimShow();
        }
    })();
</script>
@endpush
