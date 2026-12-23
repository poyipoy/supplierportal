@extends('layouts.app')

@section('title', __('claims.titles.detail', ['number' => $claim->purchaseOrder?->po_number ?? $claim->claim_number]))
@section('page-title', __('claims.titles.page', ['number' => $claim->purchaseOrder?->po_number ?? $claim->claim_number]))

@section('content')
@php
    $ngItems = $claim->inspection->items->where('status', 'ng');
    $qcEvidence = $claim->inspection->attachments;
    $hasResponse = $claim->status !== 'pending';
    $isResolved = $claim->status === 'resolved';
    $isResponded = $claim->status === 'responded';

    // Top pane: the claim's own record (one header tab keeps the "Claim Particulars" heading).
    $topTabs = [['id' => 'claim-record', 'label' => __('claims.copy.claim_particulars')]];

    // Bottom pane: satellites (1:N collections and history). The response opens first once the supplier has replied.
    $bottomTabs = [['id' => 'claim-ng', 'label' => __('claims.copy.defective_items_ng'), 'count' => $ngItems->count()]];
    if ($qcEvidence->count() > 0) {
        $bottomTabs[] = ['id' => 'claim-evidence', 'label' => __('claims.copy.qc_evidence_attachments'), 'count' => $qcEvidence->count()];
    }
    if ($hasResponse) {
        $bottomTabs[] = ['id' => 'claim-response', 'label' => __('claims.record.tab_response'), 'count' => $claim->attachments ? $claim->attachments->count() : 0];
    }
    $bottomTabs[] = ['id' => 'claim-timeline', 'label' => __('common.record_workspace.tab_timeline')];
    $bottomActive = $hasResponse ? 'claim-response' : 'claim-ng';

    // Timeline: the claim lifecycle as label/value rows with a state.
    $stepState = fn (bool $done, bool $current) => $done
        ? ['tone' => 'success', 'label' => __('common.record_workspace.step_done')]
        : ($current
            ? ['tone' => 'info', 'label' => __('common.record_workspace.step_current')]
            : ['tone' => 'neutral', 'label' => __('common.record_workspace.step_pending')]);
    $timeline = [
        [
            'label' => __('claims.record.step_submitted'),
            'detail' => $regionalFormatter->timestamp($claim->created_at, 'datetime_comma'),
            'state' => $stepState(true, false),
        ],
        [
            'label' => __('claims.record.step_response'),
            'detail' => $hasResponse
                ? $regionalFormatter->timestamp($claim->updated_at, 'datetime_comma')
                : __('claims.record.awaiting_response'),
            'state' => $stepState($hasResponse, ! $hasResponse),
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
    storage-key="purchasing.claim"
    :top-tabs="$topTabs"
    top-active="claim-record"
    :bottom-tabs="$bottomTabs"
    :bottom-active="$bottomActive"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="__('claims.titles.page', ['number' => $claim->purchaseOrder?->po_number ?? $claim->claim_number])"
            :eyebrow="__('claims.copy.material_claim_details')"
            :description="__('claims.audit_ui.detail_help', ['po' => $claim->purchaseOrder?->po_number ?? '-', 'supplier' => $claim->purchaseOrder?->supplier?->name ?? __('claims.copy.supplier')])"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('purchasing.dashboard'),
                __('purchasing.breadcrumbs.material_claims') => route('purchasing.claims.index'),
                __('claims.audit_ui.breadcrumb', ['number' => $claim->purchaseOrder?->po_number ?? $claim->claim_number]) => null,
            ]"
            :record-nav="$recordNav ?? null"
            menu-id="purchasing-claim-menu"
        >
            <x-slot:status>
                <x-status-badge type="claim" :status="$claim->status" size="lg" />
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="\App\Support\PurchasingNavigation::backUrl('purchasing.claims.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('claims.copy.back_to_claim_list') }}</span>
                </x-ui.button>
                @if($isResponded)
                    <form action="{{ route('purchasing.claims.resolve', $claim) }}" method="POST">
                        @csrf
                        <x-ui.button type="submit" size="sm">
                            <x-slot:leading><x-ui.icon name="circle-check" /></x-slot:leading>
                            {{ __('claims.copy.mark_as_resolved') }}
                        </x-ui.button>
                    </form>
                @endif
            </x-slot:actions>
            <x-slot:references>
                <x-ui.grid-command-item
                    icon="external-link"
                    :href="\App\Support\PurchasingNavigation::toRoute('qc.inspections.show', $claim->inspection)"
                >{{ __('claims.copy.view_full_qc_inspection_report') }}</x-ui.grid-command-item>
            </x-slot:references>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: claim record (General | Control | Text) --}}
    <x-ui.record-pane id="claim-record" :active="true">
        @if($claim->status === 'pending')
            <x-ui.alert tone="warning" :title="__('claims.copy.supplier_response_pending')">{{ __('common.final_review.response_deadline', ['date' => $claim->deadline ? $regionalFormatter->date($claim->deadline, 'human') : '-']) }}</x-ui.alert>
        @elseif($isResponded)
            <x-ui.alert tone="info" :title="__('claims.copy.supplier_response_received')">{{ __('claims.copy.review_the_proposed_remedy_and_mark_the_claim_as_resolved_if_it_is_satisfactory') }}</x-ui.alert>
        @elseif($isResolved)
            <x-ui.alert tone="success" :title="__('claims.copy.claim_resolved')">{{ __('claims.copy.this_claim_has_been_completed_and_marked_as_resolved') }}</x-ui.alert>
        @endif

        <x-ui.record-columns :count="3" id="claim-info">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('claims.copy.po_number')" :value="$claim->purchaseOrder?->po_number" />
                <x-ui.record-field :label="__('claims.copy.supplier')" :value="$claim->purchaseOrder?->supplier?->name" />
                <x-ui.record-field :label="__('claims.copy.submitted_by')" :value="$claim->submitter?->name" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('claims.copy.status')">
                    <x-status-badge type="claim" :status="$claim->status" />
                </x-ui.record-field>
                <x-ui.record-field :label="__('claims.copy.submitted_date')" :value="$regionalFormatter->timestamp($claim->created_at, 'datetime_comma')" :numeric="true" />
                <x-ui.record-field :label="__('claims.copy.response_deadline')" :numeric="true">
                    <span class="tw:font-bold tw:text-error">{{ $claim->deadline ? $regionalFormatter->date($claim->deadline, 'full_human') : '-' }}</span>
                </x-ui.record-field>
                @if($hasResponse)
                    <x-ui.record-field :label="__('claims.copy.response_submitted_on')" :value="$regionalFormatter->timestamp($claim->updated_at, 'datetime_comma')" :numeric="true" />
                @endif
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_text')">
                <x-ui.record-field :label="__('claims.copy.problem_description')" :wide="true">
                    <span class="tw:whitespace-pre-line">{{ $claim->description }}</span>
                </x-ui.record-field>
                <x-ui.record-field :label="__('claims.copy.expected_resolution')" :wide="true">
                    <span class="tw:whitespace-pre-line">{{ $claim->resolution_expected }}</span>
                </x-ui.record-field>
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- QC reference NG items --}}
        <x-ui.record-pane id="claim-ng" :active="$bottomActive === 'claim-ng'">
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
                                    <td class="tw:text-on-surface-variant">{{ $item->notes ?: '-' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.record-pane>

        {{-- QC evidence photos --}}
        @if($qcEvidence->count() > 0)
            <x-ui.record-pane id="claim-evidence" :active="$bottomActive === 'claim-evidence'">
                <div class="tw:grid tw:grid-cols-3 tw:md:grid-cols-4 tw:lg:grid-cols-6 tw:gap-2">
                    @foreach($qcEvidence as $att)
                        <div>
                            <a href="{{ route('attachments.show', $att) }}" class="tw:block tw:border tw:border-outline-variant tw:rounded-ui-sm tw:overflow-hidden tw:h-24 tw:bg-surface-low image-preview-trigger" title="{{ $att->file_name }}">
                                <img src="{{ route('attachments.show', $att) }}" alt="{{ __('claims.copy.qc_evidence_thumbnail_alt', ['file' => $att->file_name]) }}" width="128" height="96" loading="lazy" decoding="async" class="tw:w-full tw:h-full tw:object-cover">
                            </a>
                        </div>
                    @endforeach
                </div>
            </x-ui.record-pane>
        @endif

        {{-- Supplier response and its attachments --}}
        @if($hasResponse)
            <x-ui.record-pane id="claim-response" :active="$bottomActive === 'claim-response'">
                <x-ui.record-fields :title="__('claims.copy.supplier_response_and_resolution')">
                    <x-ui.record-field :label="__('claims.copy.response_submitted_on')" :value="$regionalFormatter->timestamp($claim->updated_at, 'datetime_comma')" :numeric="true" />
                    <x-ui.record-field :label="__('claims.record.tab_response')" :wide="true">
                        <span class="tw:whitespace-pre-line">{{ $claim->supplier_response ?? __('claims.copy.no_written_response_text_provided') }}</span>
                    </x-ui.record-field>
                </x-ui.record-fields>

                @if($claim->attachments && $claim->attachments->count() > 0)
                    <div>
                        <h2 class="tw:m-0 tw:mb-2 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('claims.copy.supplier_attachments') }}</h2>
                        <div class="tw:grid tw:grid-cols-2 tw:md:grid-cols-3 tw:gap-2">
                            @foreach($claim->attachments as $att)
                                @php
                                    $isImage = str_starts_with($att->file_type ?? '', 'image/') || preg_match('/\.(jpe?g|png|webp|gif|bmp|svg)$/i', $att->file_name);
                                @endphp
                                <div>
                                    <a href="{{ route('attachments.show', $att) }}" @unless($isImage) data-pdf-preview @endunless class="{{ $isImage ? 'image-preview-trigger ' : '' }}tw:flex tw:items-center tw:gap-2 tw:p-2.5 tw:border tw:border-outline-variant tw:rounded-ui-sm tw:no-underline tw:bg-surface tw:hover:bg-surface-low" title="{{ $att->file_name }}">
                                        <x-ui.icon :name="$isImage ? 'image' : 'file-text'" size="sm" class="tw:text-primary tw:shrink-0" />
                                        <span class="tw:text-ui-xs tw:truncate tw:text-on-surface tw:font-semibold">{{ $att->file_name }}</span>
                                    </a>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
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
