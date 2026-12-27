@extends('layouts.app')
@section('title', __('supplier_audit.title').' · '.$audit->period_label)
@section('page-title', __('supplier_audit.title'))

@section('content')
@php
    $isSubmitted = $audit->status === \App\Models\SupplierAudit::STATUS_SUBMITTED;
    $isPublished = $audit->status === \App\Models\SupplierAudit::STATUS_RESULT_PUBLISHED;
    $isCancelled = $audit->status === \App\Models\SupplierAudit::STATUS_CANCELLED;
    $isRevision = $audit->status === \App\Models\SupplierAudit::STATUS_REVISION_REQUESTED;
    $showResult = $isSubmitted || $isPublished;
    $hasResultFile = $isPublished && $audit->latestResult;

    // Bottom pane: the read-only answers, the assessment result once submitted, and the status flow.
    $bottomTabs = [
        ['id' => 'audit-answers', 'label' => __('supplier_audit.labels.answers'), 'count' => $audit->answers->count()],
    ];
    if ($showResult) {
        $bottomTabs[] = ['id' => 'audit-result', 'label' => __('supplier_audit.labels.results'), 'count' => $hasResultFile ? 1 : 0];
    }
    $bottomTabs[] = ['id' => 'audit-timeline', 'label' => __('common.record_workspace.tab_timeline')];

    // Timeline: the former status stepper, as label/state rows (real statuses only).
    $flowPosition = match ($audit->status) {
        \App\Models\SupplierAudit::STATUS_ASSIGNED,
        \App\Models\SupplierAudit::STATUS_DRAFT,
        \App\Models\SupplierAudit::STATUS_REVISION_REQUESTED => 1,
        \App\Models\SupplierAudit::STATUS_SUBMITTED => 2,
        \App\Models\SupplierAudit::STATUS_RESULT_PUBLISHED => 4,
        default => null,
    };
    $flowSteps = [
        [
            'label' => __('supplier_audit.flow.assigned'),
            'detail' => $audit->assigned_at ? $regionalFormatter->timestamp($audit->assigned_at) : null,
        ],
        [
            'label' => $isRevision ? __('supplier_audit.flow.revision') : __('supplier_audit.flow.filling'),
            'detail' => null,
        ],
        [
            'label' => __('supplier_audit.flow.submitted'),
            'detail' => $audit->submitted_at ? $regionalFormatter->timestamp($audit->submitted_at) : null,
        ],
        [
            'label' => __('supplier_audit.flow.published'),
            'detail' => null,
        ],
    ];
    $stepState = fn (int $index) => $index < $flowPosition
        ? ['tone' => 'success', 'label' => __('common.record_workspace.step_done')]
        : ($index === $flowPosition
            ? ['tone' => 'info', 'label' => __('common.record_workspace.step_current')]
            : ['tone' => 'neutral', 'label' => __('common.record_workspace.step_pending')]);
@endphp

<x-ui.record-workspace
    id="local-supplier-audit-ws"
    storage-key="local-supplier.supplier-audit"
    :bottom-tabs="$bottomTabs"
    bottom-active="audit-answers"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="local-supplier-audit-menu"
            :title="__('supplier_audit.title').' · '.$audit->period_label"
            :description="$audit->template?->title ?? __('supplier_audit.description')"
            :eyebrow="__('supplier_audit.eyebrow')"
            :breadcrumbs="[
                __('supplier_audit.title') => route('local-supplier.supplier-audits.index'),
                $audit->period_label => null,
            ]"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::supplierAuditTone($audit->status)">{{ \App\Support\StatusHelper::supplierAuditLabel($audit->status) }}</x-ui.status-chip>
                @if($audit->isLate())
                    <x-ui.status-chip tone="error" icon="clock">{{ __('supplier_audit.labels.late') }}</x-ui.status-chip>
                @endif
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="route('local-supplier.supplier-audits.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('supplier_audit.actions.back_to_list') }}</span>
                </x-ui.button>
                @can('fill', $audit)
                    <x-ui.button :href="route('local-supplier.supplier-audits.edit', $audit)" variant="primary" size="sm">
                        <x-ui.icon name="clipboard-check" size="sm" />
                        <span>{{ $progress['filled'] > 0 ? __('supplier_audit.actions.continue') : __('supplier_audit.actions.fill') }}</span>
                    </x-ui.button>
                @endcan
            </x-slot:actions>
        </x-ui.page-header>

        @if($showResult)
            <x-ui.alert tone="info" :band="true">{{ __('supplier_audit.labels.locked') }}</x-ui.alert>
        @endif
    </x-slot:header>

    {{-- Top pane: the audit's own fields (General | Control | Text). --}}
    <x-ui.record-columns :count="3">
        <x-ui.record-fields :title="__('common.record_workspace.group_general')">
            <x-ui.record-field :label="__('supplier_audit.fields.template')" :value="$audit->template?->title" />
            <x-ui.record-field :label="__('supplier_audit.fields.period')" :value="$audit->period_label" />
            <x-ui.record-field :label="__('supplier_audit.fields.assigned_at')" :value="$audit->assigned_at ? $regionalFormatter->timestamp($audit->assigned_at) : null" :numeric="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('supplier_audit.fields.status')">
                <x-ui.status-chip :tone="\App\Support\StatusHelper::supplierAuditTone($audit->status)" size="sm">{{ \App\Support\StatusHelper::supplierAuditLabel($audit->status) }}</x-ui.status-chip>
                @if($audit->isLate())
                    <x-ui.status-chip tone="error" size="sm" icon="clock">{{ __('supplier_audit.labels.late') }}</x-ui.status-chip>
                @endif
            </x-ui.record-field>
            <x-ui.record-field :label="__('supplier_audit.fields.due_date')" :value="$audit->due_date ? $regionalFormatter->date($audit->due_date) : __('supplier_audit.fields.no_deadline')" :numeric="true" />
            <x-ui.record-field :label="__('supplier_audit.fields.submitted_at')" :value="$audit->submitted_at ? $regionalFormatter->timestamp($audit->submitted_at) : null" :numeric="true" />
            <x-ui.record-field :label="__('supplier_audit.fields.progress')" :value="__('supplier_audit.labels.progress', $progress)" :numeric="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_text')">
            <x-ui.record-field :label="__('supplier_audit.fields.revision_note')" :value="$isRevision ? $audit->revision_note : null" :wide="true" />
            <x-ui.record-field :label="__('supplier_audit.fields.cancel_reason')" :value="$isCancelled ? $audit->cancel_reason : null" :wide="true" />
        </x-ui.record-fields>
    </x-ui.record-columns>

    <div class="tw:mt-4" data-ops-analytics-root>
        <script type="application/json" data-ops-analytics-i18n>@json(array_merge(__('charts.operations'), __('charts.legend')))</script>
        <x-ui.chart
            id="localAuditSectionAchievementChart"
            :label="__('charts.operations.audit_title')"
            :title="__('charts.operations.audit_title')"
            :subtitle="__('charts.operations.audit_subtitle')"
            direction="higher"
            :formula-version="$audit->usesScale() ? 'audit-scale-v2' : 'audit-yesno-v1'"
            :methodology="__('charts.operations.audit_methodology')"
            :analytics-endpoint="route('local-supplier.analytics.supplier-audits.show', $audit)"
            analytics-kind="operations-audit-sections"
            export-filename="supplier-audit-sections"
            :deferred="true"
            :show-toolbar="true"
            :show-csv-export="true"
            :empty-message="__('charts.operations.empty_audit')"
            plot-class="tw:h-72"
        >
            <x-slot:toolbar>
                <button type="button" class="ui-chart-aa__tool-btn" data-audit-sort="lowest" aria-pressed="true">{{ __('charts.operations.sort_lowest') }}</button>
                <button type="button" class="ui-chart-aa__tool-btn" data-audit-sort="order" aria-pressed="false">{{ __('charts.operations.sort_order') }}</button>
            </x-slot:toolbar>
            <x-slot:scope>{{ $audit->period_label }}</x-slot:scope>
            <x-slot:table>
                <table class="ui-table tw:w-full tw:m-0">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('charts.operations.col_section') }}</th>
                            <th scope="col">{{ __('charts.operations.col_achievement') }}</th>
                            <th scope="col">{{ __('charts.operations.col_score') }}</th>
                            <th scope="col">{{ __('charts.operations.col_coverage') }}</th>
                        </tr>
                    </thead>
                    <tbody data-adasi-chart-table-body></tbody>
                </table>
            </x-slot:table>
        </x-ui.chart>
    </div>

    <x-slot:bottom>
        {{-- Answers: the read-only answer sections. --}}
        <x-ui.record-pane id="audit-answers" :active="true">
            @include('supplier-audits._answers-readonly', ['sections' => $sections, 'scale' => $audit->usesScale()])
        </x-ui.record-pane>

        {{-- Assessment result: the latest published file (older files stay Purchasing-only). --}}
        @if($showResult)
            <x-ui.record-pane id="audit-result" data-supplier-audit-result>
                @if($hasResultFile)
                    <div class="tw:flex tw:flex-col tw:gap-3 tw:sm:flex-row tw:sm:items-center tw:sm:justify-between">
                        <span class="tw:min-w-0">
                            <span class="tw:block tw:truncate tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $audit->latestResult->file_name }}</span>
                            <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">{{ $regionalFormatter->timestamp($audit->latestResult->created_at) }}</span>
                        </span>
                        <x-ui.button :href="route('attachments.show', $audit->latestResult)" variant="primary" size="sm" data-pdf-preview>
                            <x-ui.icon name="download" size="sm" />
                            <span>{{ __('supplier_audit.actions.download_result') }}</span>
                        </x-ui.button>
                    </div>
                @else
                    <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('supplier_audit.labels.result_pending') }}</p>
                @endif
            </x-ui.record-pane>
        @endif

        {{-- Timeline: the status flow (former stepper). --}}
        <x-ui.record-pane id="audit-timeline">
            @if($flowPosition !== null)
                <x-ui.record-fields :title="__('supplier_audit.flow.label')" data-supplier-audit-flow>
                    @foreach($flowSteps as $index => $step)
                        @php $state = $stepState($index); @endphp
                        <x-ui.record-field :label="$step['label']">
                            <x-ui.status-chip :tone="$state['tone']" size="sm">{{ $state['label'] }}</x-ui.status-chip>
                            @if($step['detail'] && $index <= $flowPosition)
                                <span class="tw:ms-2 tw:font-normal tw:text-on-surface-variant ui-tabular-nums">{{ $step['detail'] }}</span>
                            @endif
                        </x-ui.record-field>
                    @endforeach
                </x-ui.record-fields>
            @else
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('supplier_audit.next_step.cancelled') }}</p>
            @endif
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection
