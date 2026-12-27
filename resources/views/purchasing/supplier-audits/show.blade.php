@extends('layouts.app')
@section('title', __('supplier_audit.title').' · '.$audit->supplierName())
@section('page-title', __('supplier_audit.title'))

@section('content')
@php
    $todayDate = \App\Support\BusinessTime::today()->toDateString();
    $deadlinePassed = $audit->due_date !== null && $audit->due_date->toDateString() < $todayDate;
    $isPublished = $audit->status === \App\Models\SupplierAudit::STATUS_RESULT_PUBLISHED;
    $isSubmitted = $audit->status === \App\Models\SupplierAudit::STATUS_SUBMITTED;
    $isCancelled = $audit->status === \App\Models\SupplierAudit::STATUS_CANCELLED;
    $isRevision = $audit->status === \App\Models\SupplierAudit::STATUS_REVISION_REQUESTED;
    $canExport = Gate::allows('export', $audit);
    $canRevise = Gate::allows('requestRevision', $audit);
    $canDeadline = Gate::allows('changeDeadline', $audit);
    $canCancel = Gate::allows('cancel', $audit);
    $scale = $audit->usesScale();

    // Top pane: the audit record (General | Control | Text).
    $topTabs = [['id' => 'audit-record', 'label' => __('supplier_audit.record.tab_audit')]];

    // Bottom pane: one satellite tab per related collection (answers, result files, timeline).
    $bottomTabs = [
        ['id' => 'audit-answers', 'label' => __('supplier_audit.labels.answers'), 'count' => $answerCounts['all']],
        ['id' => 'audit-result', 'label' => __('supplier_audit.labels.results'), 'count' => $audit->resultAttachments->count()],
        ['id' => 'audit-timeline', 'label' => __('common.record_workspace.tab_timeline')],
    ];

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
    id="supplier-audit-ws"
    storage-key="purchasing.supplier-audit"
    :top-tabs="$topTabs"
    top-active="audit-record"
    :bottom-tabs="$bottomTabs"
    bottom-active="audit-answers"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$audit->supplierName()"
            :description="$audit->template?->title"
            :eyebrow="__('supplier_audit.title')"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('purchasing.dashboard'),
                __('supplier_audit.title') => \App\Support\PurchasingNavigation::listUrl('purchasing.supplier-audits.index'),
                $audit->supplierName() => null,
            ]"
            :record-nav="$recordNav ?? null"
            menu-id="purchasing-supplier-audit-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::supplierAuditTone($audit->status)">{{ \App\Support\StatusHelper::supplierAuditLabel($audit->status) }}</x-ui.status-chip>
                @if($audit->isLate())
                    <x-ui.status-chip tone="error" icon="lock">{{ __('supplier_audit.labels.late') }} · {{ __('supplier_audit.invoice_block.chip') }}</x-ui.status-chip>
                @endif
            </x-slot:status>
            <x-slot:actions>
                <x-ui.button :href="\App\Support\PurchasingNavigation::listUrl('purchasing.supplier-audits.index')" variant="outline" size="sm">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('supplier_audit.actions.back_to_list') }}</span>
                </x-ui.button>
                @if($canExport && ($isSubmitted || $isPublished))
                    <x-ui.button :href="route('purchasing.export.supplier-audits.detail', $audit)" :variant="$isSubmitted ? 'primary' : 'outline'" size="sm"
                        data-async-export data-export-source-count="1" data-export-filtered="false"
                        data-export-row-label="{{ __('js.export.rows') }}" data-export-row-explanation="{{ __('exports.confirmation.rows_help') }}"
                        data-export-source-singular="{{ __('supplier_audit.title') }}" data-export-source-plural="{{ __('supplier_audit.title') }}">
                        <x-ui.icon name="file-spreadsheet" size="sm" /><span>{{ __('supplier_audit.actions.export') }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
            <x-slot:menu>
                @if($canRevise)
                    <x-ui.grid-command-item icon="rotate-ccw" data-open-ui-dialog="supplier-audit-revision">{{ __('supplier_audit.actions.request_revision') }}</x-ui.grid-command-item>
                @endif
                @if($canDeadline)
                    <x-ui.grid-command-item icon="calendar-clock" data-open-ui-dialog="supplier-audit-deadline">{{ __('supplier_audit.actions.change_deadline') }}</x-ui.grid-command-item>
                @endif
                @if($canCancel)
                    <x-ui.grid-command-item icon="circle-x" data-open-ui-dialog="supplier-audit-cancel">{{ __('supplier_audit.actions.cancel') }}</x-ui.grid-command-item>
                @endif
            </x-slot:menu>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Top pane: the audit's own fields (General | Control | Text). --}}
    <x-ui.record-pane id="audit-record" :active="true">
        <x-ui.record-columns :count="3">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('supplier_audit.fields.supplier')" :value="$audit->supplierName()" />
                <x-ui.record-field :label="__('supplier_audit.fields.template')" :value="trim(($audit->template?->title ?? '').' v'.($audit->template?->version ?? ''))" />
                <x-ui.record-field :label="__('supplier_audit.fields.period')" :value="$audit->period_label" />
                <x-ui.record-field :label="__('supplier_audit.fields.assigned_by')" :value="$audit->assigner?->name" />
                <x-ui.record-field :label="__('supplier_audit.fields.assigned_at')" :value="$audit->assigned_at ? $regionalFormatter->timestamp($audit->assigned_at) : null" :numeric="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('supplier_audit.fields.status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::supplierAuditTone($audit->status)" size="sm">{{ \App\Support\StatusHelper::supplierAuditLabel($audit->status) }}</x-ui.status-chip>
                    @if($audit->isLate())
                        <x-ui.status-chip tone="error" size="sm" icon="lock">{{ __('supplier_audit.labels.late') }} · {{ __('supplier_audit.invoice_block.chip') }}</x-ui.status-chip>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('supplier_audit.fields.due_date')" :numeric="true">
                    {{ $audit->due_date ? $regionalFormatter->date($audit->due_date) : __('supplier_audit.fields.no_deadline') }}
                    @if($audit->isEditableBySupplier() && $audit->dueRelativeLabel())
                        <span class="{{ $audit->isLate() ? 'tw:font-semibold tw:text-error' : '' }}">({{ $audit->dueRelativeLabel() }})</span>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('supplier_audit.fields.submitted_at')" :value="$audit->submitted_at ? $regionalFormatter->timestamp($audit->submitted_at) : null" :numeric="true" />
                @unless($isSubmitted || $isPublished || $isCancelled)
                    <x-ui.record-field :label="__('supplier_audit.fields.progress')" :numeric="true">
                        <span class="tw:inline-flex tw:items-center tw:gap-2">
                            <progress class="ui-progress tw:h-1.5 tw:w-32" value="{{ $progress['filled'] }}" max="{{ max(1, (int) $progress['total']) }}" aria-label="{{ __('supplier_audit.fields.progress') }}"></progress>
                            <span>{{ __('supplier_audit.next_step.waiting_progress', $progress) }}</span>
                        </span>
                    </x-ui.record-field>
                @endunless
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_text')">
                <x-ui.record-field :label="__('supplier_audit.fields.revision_note')" :value="$isRevision ? $audit->revision_note : null" :wide="true" />
                <x-ui.record-field :label="__('supplier_audit.fields.cancel_reason')" :value="$audit->cancel_reason" :wide="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>

        <div class="tw:mt-4" data-ops-analytics-root>
            <script type="application/json" data-ops-analytics-i18n>@json(array_merge(__('charts.operations'), __('charts.legend')))</script>
            <x-ui.chart
                id="purchasingAuditSectionAchievementChart"
                :label="__('charts.operations.audit_title')"
                :title="__('charts.operations.audit_title')"
                :subtitle="__('charts.operations.audit_subtitle')"
                direction="higher"
                :formula-version="$scale ? 'audit-scale-v2' : 'audit-yesno-v1'"
                :methodology="__('charts.operations.audit_methodology')"
                :analytics-endpoint="route('purchasing.analytics.supplier-audits.show', $audit)"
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
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Answers: summary counts and the read-only answer sections. --}}
        <x-ui.record-pane id="audit-answers" :active="true">
            <div class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-2">
                <h2 id="answers-title" class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('supplier_audit.labels.answers') }}</h2>
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" data-answer-summary>
                    <span class="tw:sr-only">{{ __('supplier_audit.labels.summary') }}:</span>
                    @if($scale)
                        @php $totals = $answerCounts['scale']; @endphp
                        {{ __('supplier_audit.labels.scale_summary', ['total' => $totals['total'], 'max' => $totals['max'], 'percent' => $totals['achievement'] !== null ? $totals['achievement'].'%' : '-']) }}
                        · {{ __('supplier_audit.labels.na_count') }} {{ $totals['na'] }} · {{ __('supplier_audit.labels.empty_count') }} {{ $totals['empty'] }}
                    @else
                        {{ __('supplier_audit.labels.yes_count') }} {{ $answerCounts['yes'] }} · {{ __('supplier_audit.labels.no_count') }} {{ $answerCounts['no'] }} · {{ __('supplier_audit.labels.empty_count') }} {{ $answerCounts['empty'] }}
                    @endif
                </p>
            </div>
            @include('supplier-audits._answers-readonly', ['sections' => $sections, 'scale' => $scale])
        </x-ui.record-pane>

        {{-- Assessment result: what to do next for this status, result upload and published files. --}}
        <x-ui.record-pane id="audit-result" data-next-step="{{ strtolower($audit->status) }}">
            <h2 id="next-step-title" class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('supplier_audit.labels.results') }}</h2>
            @if($isSubmitted)
                <div class="tw:grid tw:max-w-xl tw:gap-3">
                    <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('supplier_audit.next_step.assess') }}</p>
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" style="text-wrap: pretty;">{{ $scale ? __('supplier_audit.labels.summary_help_scale') : __('supplier_audit.labels.summary_help') }}</p>
                    <p class="tw:m-0 tw:mt-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('supplier_audit.next_step.upload') }}</p>
                    @include('purchasing.supplier-audits._result-form', ['audit' => $audit, 'replacing' => false])
                </div>
            @elseif($isPublished)
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface">{{ __('supplier_audit.next_step.published') }}</p>
                <div class="tw:grid tw:max-w-xl tw:gap-4">
                    @include('purchasing.supplier-audits._result-files', ['audit' => $audit])
                    <div class="tw:grid tw:content-start tw:gap-2">
                        <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ __('supplier_audit.actions.replace_result') }}</p>
                        @include('purchasing.supplier-audits._result-form', ['audit' => $audit, 'replacing' => true])
                    </div>
                </div>
            @elseif($isCancelled)
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface">{{ __('supplier_audit.next_step.cancelled') }}</p>
            @else
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface">{{ __('supplier_audit.next_step.waiting') }}</p>
            @endif
        </x-ui.record-pane>

        {{-- Timeline: status flow (former stepper) and the status history. --}}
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
            @endif

            <x-ui.record-fields :title="__('supplier_audit.labels.history')" data-supplier-audit-history>
                @foreach($audit->statusHistories->reverse() as $history)
                    <x-ui.record-field :label="__('supplier_audit.history.events.'.$history->event)">
                        <span class="ui-tabular-nums">{{ $regionalFormatter->timestamp($history->created_at) }}</span>
                        <span class="tw:text-on-surface-variant">· {{ __('supplier_audit.history.by', ['name' => $history->actor?->name ?? '-']) }}</span>
                        @if($history->notes)
                            <span class="tw:block tw:font-normal tw:text-on-surface" style="text-wrap: pretty;">{{ $history->notes }}</span>
                        @endif
                    </x-ui.record-field>
                @endforeach
            </x-ui.record-fields>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

@if($canDeadline)
    <x-ui.dialog name="supplier-audit-deadline" :title="__('supplier_audit.deadline.change_title')" :description="__('supplier_audit.deadline.change_help')">
        <form method="POST" action="{{ route('purchasing.supplier-audits.deadline', $audit) }}" id="supplierAuditDeadlineForm" data-async-submit class="tw:grid tw:gap-4">
            @csrf
            <x-ui.date-picker name="due_date" id="due_date_change" :label="__('supplier_audit.fields.due_date')" :value="$audit->due_date?->toDateString()" :min="$todayDate" />
            <x-ui.textarea name="reason" id="due_date_change_reason" :label="__('supplier_audit.deadline.reason')" rows="2" maxlength="500" />
        </form>
        @if($audit->due_date)
            <form method="POST" action="{{ route('purchasing.supplier-audits.deadline', $audit) }}" id="supplierAuditDeadlineRemoveForm" data-async-submit>
                @csrf
                <input type="hidden" name="due_date" value="">
            </form>
        @endif
        <x-slot:actions>
            <x-ui.button type="button" variant="outline" data-close-ui-dialog="supplier-audit-deadline">{{ __('supplier_audit.actions.close') }}</x-ui.button>
            @if($audit->due_date)
                <x-ui.button type="submit" form="supplierAuditDeadlineRemoveForm" variant="danger-outline">{{ __('supplier_audit.deadline.remove') }}</x-ui.button>
            @endif
            <x-ui.button type="submit" form="supplierAuditDeadlineForm" variant="primary">{{ __('supplier_audit.deadline.save') }}</x-ui.button>
        </x-slot:actions>
    </x-ui.dialog>
@endif

@if($canRevise)
    <x-ui.dialog name="supplier-audit-revision" :title="__('supplier_audit.revision.title')" :description="__('supplier_audit.revision.help')">
        <form method="POST" action="{{ route('purchasing.supplier-audits.request-revision', $audit) }}" id="supplierAuditRevisionForm" data-async-submit class="tw:grid tw:gap-4"
            x-data="adasiSupplierAuditRevision" data-alpine-config="{{ json_encode(['changeDue' => (bool) $deadlinePassed], JSON_UNESCAPED_UNICODE) }}">
            @csrf
            <x-ui.textarea name="note" id="supplier_audit_revision_note" :label="__('supplier_audit.fields.revision_note')" rows="4" required maxlength="2000" />
            <label class="tw:inline-flex tw:min-h-10 tw:cursor-pointer tw:items-center tw:gap-2 tw:text-ui-sm" for="supplier_audit_change_due_date">
                <input type="hidden" name="change_due_date" value="0">
                <input type="checkbox" class="ui-check tw:m-0" id="supplier_audit_change_due_date" name="change_due_date" value="1" x-model="changeDue">
                <span>{{ __('supplier_audit.deadline.change_on_revision') }}</span>
            </label>
            @if($deadlinePassed)
                <p class="tw:m-0 tw:flex tw:items-start tw:gap-1.5 tw:text-ui-xs tw:text-on-surface" x-show="isNotChangeDue" role="status">
                    <x-ui.icon name="triangle-alert" size="sm" class="tw:mt-0.5 tw:shrink-0 tw:text-warning" /> <span>{{ __('supplier_audit.deadline.revision_warning') }}</span>
                </p>
            @endif
            <div x-show="changeDue" x-cloak>
                <x-ui.date-picker name="due_date" id="due_date_revision" :label="__('supplier_audit.fields.due_date')" :min="$todayDate" :helper="__('supplier_audit.deadline.change_help')" />
            </div>
        </form>
        <x-slot:actions>
            <x-ui.button type="button" variant="outline" data-close-ui-dialog="supplier-audit-revision">{{ __('supplier_audit.actions.close') }}</x-ui.button>
            <x-ui.button type="submit" form="supplierAuditRevisionForm" variant="primary">{{ __('supplier_audit.revision.submit') }}</x-ui.button>
        </x-slot:actions>
    </x-ui.dialog>
@endif

@if($canCancel)
    <x-ui.dialog name="supplier-audit-cancel" :title="__('supplier_audit.cancel.title')" :description="__('supplier_audit.cancel.help')">
        <form method="POST" action="{{ route('purchasing.supplier-audits.cancel', $audit) }}" id="supplierAuditCancelForm" data-async-submit class="tw:grid tw:gap-4">
            @csrf
            <x-ui.textarea name="reason" id="supplier_audit_cancel_reason" :label="__('supplier_audit.fields.cancel_reason')" rows="3" required maxlength="2000" />
        </form>
        <x-slot:actions>
            <x-ui.button type="button" variant="outline" data-close-ui-dialog="supplier-audit-cancel">{{ __('supplier_audit.actions.close') }}</x-ui.button>
            <x-ui.button type="submit" form="supplierAuditCancelForm" variant="danger">{{ __('supplier_audit.confirm.cancel_confirm') }}</x-ui.button>
        </x-slot:actions>
    </x-ui.dialog>
@endif
@endsection
