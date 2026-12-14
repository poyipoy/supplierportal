@extends('layouts.app')

@section('title', __('purchasing.copy.detail_purchase_requisition').': '.($pr->pr_number ?? __('purchasing.copy.draft')).' - ADASI Portal')
@section('page-title', __('purchasing.copy.detail_purchase_requisition').': '.($pr->pr_number ?? __('purchasing.copy.draft')))

@section('content')
@php
    $hasReachedSubmitted = in_array($pr->status, ['submitted', 'rejected', 'bidding', 'completed', 'cancelled'], true);
    $hasReachedBidding = in_array($pr->status, ['bidding', 'completed'], true);
    $isCancelled = $pr->isCancelled();
    $isOwner = $pr->created_by === auth()->id();
    $backUrl = \App\Support\PurchasingNavigation::backUrl('purchasing.requisitions.index');

    $prItemsLocal = \App\Support\Grid\ProcurementDetailLocalGrids::prItems($pr->items, $regionalFormatter, $pr, request());
    $prQuotationsLocal = \App\Support\Grid\ProcurementDetailLocalGrids::prQuotations($pr, $quotations, $lowestTotalIdr, $submittedQuotationCount, $regionalFormatter, request());
    $discussionQuotations = $pr->quotations
        ? $pr->quotations->whereIn('status', ['submitted', 'revision_requested', 'accepted'])->unique('supplier_id')
        : collect();

    // Bottom pane: one satellite tab per 1:N collection of the requisition (Infor LN record pattern).
    $bottomTabs = [
        ['id' => 'pr-materials', 'label' => __('procurement.pr_record.tab_materials'), 'count' => $pr->items->count()],
        ['id' => 'pr-quotations', 'label' => __('procurement.pr_record.tab_quotations'), 'count' => $quotations->count()],
    ];
    if ($discussionQuotations->isNotEmpty()) {
        $bottomTabs[] = ['id' => 'pr-discussions', 'label' => __('purchasing.copy.supplier_discussions'), 'count' => $discussionQuotations->count()];
    }
    if ($invitationEvents->isNotEmpty()) {
        $bottomTabs[] = ['id' => 'pr-invitations', 'label' => __('purchasing.copy.invitation_history'), 'count' => $invitationEvents->count()];
    }
    $bottomTabs[] = ['id' => 'pr-timeline', 'label' => __('common.record_workspace.tab_timeline')];

    // Control group: guidance that used to be an alert card in the sidebar.
    $workflowNote = match (true) {
        $isCancelled => null,
        ! $isOwner => __('purchasing.copy.read_only_access').': '.__('common.final_review.created_by', ['name' => $pr->creator->name ?? __('purchasing.copy.another_purchasing_user')]),
        $pr->status === 'draft' => __('purchasing.copy.complete_the_material_list_before_submitting_this_requisition'),
        $pr->status === 'rejected' => __('purchasing.copy.review_the_recorded_notes_and_revise_the_requisition_before_resubmitting'),
        default => __('purchasing.copy.this_requisition_has_been_submitted_and_is_active_in_procurement'),
    };

    // Timeline: the former workflow progress list, as label/value rows with a state.
    $stepState = fn (bool $done, bool $current) => $done
        ? ['tone' => 'success', 'label' => __('common.record_workspace.step_done')]
        : ($current
            ? ['tone' => 'info', 'label' => __('common.record_workspace.step_current')]
            : ['tone' => 'neutral', 'label' => __('common.record_workspace.step_pending')]);
    $timeline = [
        [
            'label' => __('purchasing.copy.created_draft'),
            'detail' => $regionalFormatter->timestamp($pr->created_at, 'datetime_comma'),
            'state' => $stepState(true, false),
        ],
        [
            'label' => __('purchasing.copy.submitted'),
            'detail' => $hasReachedSubmitted ? $regionalFormatter->timestamp($pr->updated_at, 'datetime_comma') : null,
            'state' => $stepState($hasReachedSubmitted, false),
        ],
    ];
    if ($isCancelled) {
        $timeline[] = [
            'label' => __('status.pr.cancelled'),
            'detail' => $pr->cancelled_at ? $regionalFormatter->timestamp($pr->cancelled_at, 'datetime_comma') : null,
            'state' => ['tone' => 'error', 'label' => __('status.pr.cancelled')],
        ];
    } else {
        $timeline[] = [
            'label' => __('purchasing.copy.supplier_bidding'),
            'detail' => null,
            'state' => $stepState($pr->status === 'completed', $pr->status === 'bidding'),
        ];
    }
@endphp

<x-ui.record-workspace
    id="pr-ws"
    storage-key="purchasing.pr"
    :bottom-tabs="$bottomTabs"
    bottom-active="pr-materials"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="$pr->pr_number ?? __('purchasing.closure.pr_draft')"
            :eyebrow="__('purchasing.copy.purchase_requisition_details')"
            :description="__('purchasing.copy.review_material_requirements_invited_suppliers_quotation_responses_and_workflow_progress')"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('purchasing.dashboard'),
                __('purchasing.copy.purchase_requisition') => $backUrl,
                ($pr->pr_number ?? __('purchasing.copy.draft')) => null,
            ]"
            :record-nav="$recordNav ?? null"
            menu-id="purchasing-pr-menu"
        >
            <x-slot:status>
                <x-status-badge type="pr" :status="$pr->status" size="lg" />
                @if($pr->status === 'bidding')
                    <span
                        class="ui-tabular-nums tw:ms-2 tw:inline-flex tw:items-center tw:rounded-ui-xs tw:border tw:border-primary tw:bg-primary-container tw:px-2.5 tw:py-1 tw:text-ui-xs tw:font-semibold tw:text-primary-container-foreground"
                        title="{{ __('purchasing.a11y.quotation_count', ['count' => $submittedQuotationCount]) }}"
                        aria-label="{{ __('purchasing.a11y.quotation_count', ['count' => $submittedQuotationCount]) }}"
                    >
                        <x-ui.icon name="users" size="sm" class="tw:me-1" />
                        {{ trans_choice('purchasing.summary.quotations', $submittedQuotationCount, ['count' => $submittedQuotationCount]) }}
                    </span>
                @endif
            </x-slot:status>
            <x-slot:actions>
                @if(! $isCancelled && $isOwner && $pr->status === 'draft')
                    <x-ui.button :href="\App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.edit', $pr)" variant="outline" size="sm">
                        <x-ui.icon name="square-pen" size="sm" />
                        <span>{{ __('purchasing.copy.edit_draft') }}</span>
                    </x-ui.button>
                    <form action="{{ route('purchasing.requisitions.submit', $pr) }}" method="POST">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="return_url" value="{{ request('return_url') }}">
                        <x-ui.button type="button" class="btn-submit" size="sm">
                            <x-ui.icon name="send" size="sm" />
                            <span>{{ __('purchasing.copy.submit_requisition') }}</span>
                        </x-ui.button>
                    </form>
                @elseif(! $isCancelled && $isOwner && $pr->status === 'rejected')
                    <x-ui.button :href="\App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.edit', $pr)" variant="danger" size="sm">
                        <x-ui.icon name="rotate-ccw" size="sm" />
                        <span>{{ __('purchasing.copy.revise_resubmit') }}</span>
                    </x-ui.button>
                @endif
                @if($canCancelPr)
                    <x-ui.button
                        type="button"
                        id="btn-cancel-pr"
                        variant="danger-outline"
                        size="sm"
                        x-data
                        x-on:click="$dispatch('open-ui-dialog', 'cancel-pr-dialog')"
                    >
                        <x-ui.icon name="x-circle" size="sm" />
                        <span>{{ __('purchasing.copy.cancel_pr') }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
            <x-slot:references>
                <x-ui.grid-command-item
                    icon="git-branch"
                    data-smart-panel-trigger
                    data-entity-type="import-pr"
                    :data-entity-hash="$pr->hashid"
                    :data-smart-panel-url="\App\Support\PortalPath::routePath('context-panel.show', ['entityType' => 'import-pr', 'hash' => $pr->hashid])"
                >{{ __('smart_panel.trigger') }}</x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:menu>
                <x-ui.grid-command-item icon="arrow-left" :href="$backUrl">{{ __('purchasing.copy.back_to_requisitions') }}</x-ui.grid-command-item>
                @if($canManageSuppliers)
                    <x-ui.grid-command-item
                        icon="user-plus"
                        id="btn-manage-suppliers"
                        x-data
                        x-on:click="$dispatch('open-ui-dialog', 'manage-pr-suppliers')"
                    >{{ __('purchasing.copy.manage_invited_suppliers') }}</x-ui.grid-command-item>
                @endif
                <x-ui.grid-command-item
                    icon="file-spreadsheet"
                    :href="route('purchasing.export.requisitions.detail', $pr)"
                    data-async-export
                    data-export-source-singular="{{ __('exports.sources.requisition') }}"
                    data-export-source-plural="{{ __('exports.sources.requisitions') }}"
                    data-export-source-count="1"
                    data-export-filtered="false"
                    data-export-row-label="{{ __('purchasing.copy.material_rows') }}"
                    data-export-row-explanation="{{ __('purchasing.copy.each_material_item_will_be_written_as_a_separate_excel_row') }}"
                >{{ __('purchasing.copy.export_excel') }}</x-ui.grid-command-item>
            </x-slot:menu>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Top pane: the requisition's own fields (General | Control | Text). --}}
    <x-ui.record-columns :count="3">
        <x-ui.record-fields :title="__('common.record_workspace.group_general')">
            <x-ui.record-field :label="__('purchasing.copy.purchase_requisition')" :value="$pr->pr_number ?? __('purchasing.closure.pr_draft')" :numeric="true" />
            <x-ui.record-field :label="__('purchasing.copy.procurement_period')" :value="$pr->period->display_label" />
            <x-ui.record-field :label="__('purchasing.copy.created_by')" :value="$pr->creator->name ?? null" />
            <x-ui.record-field :label="__('procurement.logistics.port_of_discharge')" :value="\App\Support\Procurement\LogisticsTerms::portLabel($pr->port_of_discharge)" />
            <x-ui.record-field :label="__('procurement.logistics.incoterm')" :value="\App\Support\Procurement\LogisticsTerms::incotermLabel($pr->incoterm)" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('purchasing.copy.status')">
                <x-status-badge type="pr" :status="$pr->status" />
            </x-ui.record-field>
            @if($hasReachedSubmitted)
                <x-ui.record-field :label="__('purchasing.copy.incoming_supplier_quotations')" :value="(string) $submittedQuotationCount" :numeric="true" />
            @endif
            <x-ui.record-field :label="__('purchasing.copy.date_created')" :value="$regionalFormatter->timestamp($pr->created_at, 'datetime_comma')" :numeric="true" />
            <x-ui.record-field id="prItemTotals" :label="__('procurement.totals.total')" :numeric="true">
                <span class="tw:me-4">{{ __('procurement.totals.total_qty') }}: {{ $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($totalQty)) }}</span>
                <span>{{ __('procurement.totals.total_kg') }}: {{ $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($totalKg)) }} kg</span>
            </x-ui.record-field>
            @if($isCancelled)
                <x-ui.record-field :label="__('procurement.pr_record.cancelled_by')" :value="$pr->cancelledBy?->name" />
                <x-ui.record-field :label="__('procurement.pr_record.cancelled_at')" :value="$pr->cancelled_at ? $regionalFormatter->timestamp($pr->cancelled_at, 'datetime_comma') : null" :numeric="true" />
            @endif
            @if($workflowNote)
                <x-ui.record-field :label="__('procurement.pr_record.workflow')" :value="$workflowNote" :wide="true" />
            @endif
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_text')">
            <x-ui.record-field :label="__('purchasing.copy.requisition_notes')" :wide="true">
                @if($pr->notes)
                    <span class="tw:whitespace-pre-line">{{ $pr->notes }}</span>
                @else
                    {{ __('purchasing.copy.no_additional_instructions_provided') }}
                @endif
            </x-ui.record-field>
            <x-ui.record-field :label="__('purchasing.copy.invited_suppliers')" :wide="true">
                @if($pr->invitedSuppliers->isEmpty())
                    <span class="ui-status-chip ui-status-chip--neutral">{{ __('purchasing.copy.all_registered_suppliers') }}</span>
                @else
                    <span class="tw:inline-flex tw:flex-wrap tw:gap-1.5">
                        @foreach($pr->invitedSuppliers as $supplier)
                            <span class="ui-status-chip ui-status-chip--info">{{ $supplier->supplier->company_name ?? $supplier->name }}</span>
                        @endforeach
                    </span>
                @endif
            </x-ui.record-field>
            @if($isCancelled && $pr->cancellation_reason)
                <x-ui.record-field :label="__('purchasing.copy.cancellation_reason')" :wide="true">
                    <span class="tw:whitespace-pre-line">{{ $pr->cancellation_reason }}</span>
                </x-ui.record-field>
            @endif
        </x-ui.record-fields>
    </x-ui.record-columns>

    <x-slot:bottom>
        {{-- Material requirement lines --}}
        <x-ui.record-pane id="pr-materials" :active="true" :fill="true">
            <x-ui.ag-grid
                id="prItemsGrid"
                variant="detail"
                mode="local"
                drill-action="detail"
                height="var(--ui-record-grid-height, 24rem)"
                :columns="$prItemsLocal['columns']"
                :initial-rows="$prItemsLocal['rows']"
                :local-total="$prItemsLocal['total']"
                :local-truncated="$prItemsLocal['truncated']"
                :aria-label="__('procurement.tables.pr_items')"
            />
        </x-ui.record-pane>

        {{-- Incoming supplier quotations --}}
        <x-ui.record-pane id="pr-quotations" :fill="$quotations->isNotEmpty()">
            @if($quotations->isEmpty())
                <x-ui.empty-state
                    icon="inbox"
                    :title="__('purchasing.copy.no_quotations_received_yet')"
                    :description="__('purchasing.copy.supplier_responses_will_appear_here_as_soon_as_they_submit_their_pricing')"
                />
            @else
                <x-ui.ag-grid
                    id="prQuotationsGrid"
                    variant="detail"
                    mode="local"
                    drill-action="detail"
                    height="var(--ui-record-grid-height, 24rem)"
                    :columns="$prQuotationsLocal['columns']"
                    :initial-rows="$prQuotationsLocal['rows']"
                    :local-total="$prQuotationsLocal['total']"
                    :local-truncated="$prQuotationsLocal['truncated']"
                    :aria-label="__('purchasing.copy.incoming_supplier_quotations')"
                />
            @endif
        </x-ui.record-pane>

        {{-- Supplier chat channels --}}
        @if($discussionQuotations->isNotEmpty())
            <x-ui.record-pane id="pr-discussions">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.copy.open_direct_supplier_chat_threads_for_this_pr') }}</p>
                <div class="tw:flex tw:flex-wrap tw:gap-2">
                    @foreach($discussionQuotations as $quotation)
                        <form action="{{ route('purchasing.conversations.start.pr', ['pr_id' => $pr, 'supplier_id' => $quotation->supplier]) }}" method="POST" data-chat-start-form data-managed-submit>
                            @csrf
                            <input type="hidden" name="return_url" value="{{ \App\Support\PurchasingNavigation::currentUrlForReturn() }}">
                            <x-ui.button type="submit" variant="outline" size="sm" class="tw:justify-start">
                                <x-ui.icon name="message-square" size="sm" class="tw:text-primary tw:shrink-0" />
                                <span class="tw:truncate tw:font-semibold">{{ $quotation->supplier->supplier->company_name ?? $quotation->supplier->name }}</span>
                            </x-ui.button>
                        </form>
                    @endforeach
                </div>
            </x-ui.record-pane>
        @endif

        {{-- Invitation history (supplier changes after submit) --}}
        @if($invitationEvents->isNotEmpty())
            <x-ui.record-pane id="pr-invitations">
                <x-ui.record-fields :title="__('purchasing.copy.invitation_history')">
                    @foreach($invitationEvents as $event)
                        <x-ui.record-field :label="$regionalFormatter->timestamp($event->created_at, 'datetime_comma')" :numeric="true" :wide="true">
                            <span class="tw:font-semibold">{{ __($event->event === \App\Models\PrSupplierInvitationEvent::ADDED ? 'purchasing.copy.invitation_event_added' : 'purchasing.copy.invitation_event_removed', ['supplier' => $event->supplier?->supplier?->company_name ?? $event->supplier?->name ?? '-', 'actor' => $event->actor?->name ?? '-']) }}</span>
                            @if($event->reason)
                                <span class="tw:block tw:font-normal tw:text-on-surface-variant">{{ __('purchasing.copy.invitation_event_reason', ['reason' => $event->reason]) }}</span>
                            @endif
                        </x-ui.record-field>
                    @endforeach
                </x-ui.record-fields>
            </x-ui.record-pane>
        @endif

        {{-- Timeline: workflow progress (replaces the former progress list). --}}
        <x-ui.record-pane id="pr-timeline">
            <x-ui.record-fields :title="__('purchasing.copy.workflow_progress')">
                @foreach($timeline as $step)
                    <x-ui.record-field :label="$step['label']">
                        <x-ui.status-chip :tone="$step['state']['tone']" size="sm">{{ $step['state']['label'] }}</x-ui.status-chip>
                        @if($step['detail'])
                            <span class="tw:ms-2 tw:font-normal tw:text-on-surface-variant ui-tabular-nums">{{ $step['detail'] }}</span>
                        @endif
                    </x-ui.record-field>
                @endforeach
            </x-ui.record-fields>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>

@if($canManageSuppliers)
    <x-ui.dialog name="manage-pr-suppliers" maxWidth="2xl"
                 :show="$errors->has('supplier_ids') || $errors->has('supplier') || $errors->has('reason')"
                 :title="__('purchasing.copy.manage_invited_suppliers')"
                 :description="__('purchasing.copy.manage_invited_suppliers_description')">
        <div
            x-data="{
                pendingRemove: null,
                removeReason: '',
                confirmTemplate: @js(__('purchasing.copy.invitation_remove_confirm_text')),
                startRemove(actionUrl, supplierName) {
                    this.pendingRemove = { actionUrl, supplierName };
                    this.removeReason = '';
                    this.$nextTick(() => this.$refs.keepRemoveBtn?.focus({ preventScroll: true }));
                },
                cancelRemove() {
                    this.pendingRemove = null;
                    this.removeReason = '';
                },
            }"
            x-on:close-ui-dialog.window="if ($event.detail === 'manage-pr-suppliers' || $event.detail?.name === 'manage-pr-suppliers') cancelRemove()"
        >
            @if($errors->has('supplier_ids') || $errors->has('supplier') || $errors->has('reason'))
                <x-ui.alert tone="error" :title="__('purchasing.copy.invitation_change_failed')" class="tw:mb-4">
                    {{ $errors->first('supplier_ids') ?: ($errors->first('supplier') ?: $errors->first('reason')) }}
                </x-ui.alert>
            @endif

            <section aria-labelledby="pr-invited-list-title" class="tw:mb-5">
                <h3 id="pr-invited-list-title" class="tw:m-0 tw:mb-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.copy.invited_suppliers') }}</h3>
                <ul class="tw:m-0 tw:grid tw:list-none tw:gap-2 tw:p-0">
                    @foreach($pr->invitedSuppliers as $invited)
                        @php
                            $invitedName = $invited->supplier->company_name ?? $invited->name;
                            $hasQuotation = in_array((int) $invited->id, $suppliersWithQuotation, true);
                            $isLastInvited = $pr->invitedSuppliers->count() <= 1;
                            $removeBlockedReason = $hasQuotation
                                ? __('purchasing.copy.invitation_cannot_remove_with_quotation')
                                : ($isLastInvited ? __('purchasing.copy.invitation_cannot_remove_last') : null);
                            $removeAccessibleLabel = __('purchasing.copy.invitation_remove_action_label', ['supplier' => $invitedName]);
                        @endphp
                        <li class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:rounded-lg tw:border tw:border-outline-variant tw:p-2.5">
                            <div class="tw:min-w-0">
                                <span class="tw:block tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $invitedName }}</span>
                                @if($removeBlockedReason)
                                    <span id="invited-lock-{{ $invited->id }}" class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ $removeBlockedReason }}</span>
                                @endif
                            </div>
                            @if($removeBlockedReason)
                                <x-ui.button type="button" variant="outline" size="sm" disabled aria-label="{{ $removeAccessibleLabel }}" aria-describedby="invited-lock-{{ $invited->id }}">
                                    <x-ui.icon name="user-minus" size="sm" />
                                    <span>{{ __('purchasing.copy.invitation_remove_supplier') }}</span>
                                </x-ui.button>
                            @else
                                <x-ui.button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="js-remove-invited"
                                    aria-label="{{ $removeAccessibleLabel }}"
                                    x-on:click="startRemove({{ \Illuminate\Support\Js::from(route('purchasing.requisitions.suppliers.destroy', [$pr, $invited])) }}, {{ \Illuminate\Support\Js::from($invitedName) }})"
                                >
                                    <x-ui.icon name="user-minus" size="sm" />
                                    <span>{{ __('purchasing.copy.invitation_remove_supplier') }}</span>
                                </x-ui.button>
                            @endif
                        </li>
                    @endforeach
                </ul>

                <div
                    x-show="pendingRemove !== null"
                    x-cloak
                    class="tw:mt-3 tw:rounded-ui-md tw:border tw:border-error tw:bg-error-container tw:p-3.5 tw:text-on-error-container"
                    role="region"
                    aria-labelledby="confirm-remove-supplier-title"
                >
                    <h4 id="confirm-remove-supplier-title" class="tw:m-0 tw:text-ui-sm tw:font-semibold">{{ __('purchasing.copy.invitation_remove_confirm_title') }}</h4>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs" x-text="pendingRemove ? confirmTemplate.replace(':supplier', pendingRemove.supplierName) : ''"></p>
                    <form x-bind:action="pendingRemove?.actionUrl || '#'" method="POST" class="tw:mt-3 tw:grid tw:gap-2.5">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="return_url" value="{{ \App\Support\PurchasingNavigation::currentUrlForReturn() }}">
                        <div>
                            <label for="remove-supplier-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.copy.invitation_remove_reason_label') }}</label>
                            <textarea
                                id="remove-supplier-reason"
                                name="reason"
                                rows="2"
                                maxlength="500"
                                x-model="removeReason"
                                aria-describedby="remove-supplier-reason-hint"
                                placeholder="{{ __('purchasing.copy.invitation_remove_reason_placeholder') }}"
                                class="ui-textarea tw:mt-1"
                            ></textarea>
                            <p id="remove-supplier-reason-hint" class="tw:m-0 tw:mt-1 tw:text-ui-xs">{{ __('purchasing.copy.invitation_remove_reason_hint') }}</p>
                        </div>
                        <div class="tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
                            <x-ui.button type="button" variant="outline" size="sm" x-ref="keepRemoveBtn" x-on:click="cancelRemove()">
                                {{ __('purchasing.copy.invitation_keep_supplier') }}
                            </x-ui.button>
                            <x-ui.button type="submit" variant="danger" size="sm">
                                <x-ui.icon name="user-minus" size="sm" />
                                <span>{{ __('purchasing.copy.invitation_remove_supplier') }}</span>
                            </x-ui.button>
                        </div>
                    </form>
                </div>
            </section>

            <form id="add-pr-suppliers-form" action="{{ route('purchasing.requisitions.suppliers.store', $pr) }}" method="POST">
                @csrf
                <input type="hidden" name="return_url" value="{{ \App\Support\PurchasingNavigation::currentUrlForReturn() }}">
                <fieldset class="tw:m-0 tw:min-w-0 tw:border-0 tw:p-0">
                    <legend class="tw:mb-2 tw:p-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.copy.invitation_add_suppliers') }}</legend>
                    @forelse($invitableSuppliers as $candidate)
                        @php($wasPreviouslyRemoved = in_array((int) $candidate->id, $cancelledSupplierIds, true))
                        <div class="ui-check-group tw:mb-1.5">
                            <input class="ui-check" type="checkbox" name="supplier_ids[]" value="{{ $candidate->id }}" id="invite-supplier-{{ $candidate->id }}" @checked(collect(old('supplier_ids', []))->contains($candidate->id))>
                            <label class="tw:cursor-pointer tw:text-ui-sm tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1.5" for="invite-supplier-{{ $candidate->id }}">
                                <span>{{ $candidate->supplier->company_name ?? $candidate->name }}</span>
                                @if($wasPreviouslyRemoved)
                                    <span class="ui-status-chip ui-status-chip--neutral">{{ __('purchasing.copy.invitation_previously_removed') }}</span>
                                @endif
                            </label>
                        </div>
                    @empty
                        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('purchasing.copy.invitation_no_suppliers_to_add') }}</p>
                    @endforelse
                </fieldset>
            </form>
        </div>

        <x-slot:actions>
            <x-ui.button type="button" variant="outline" data-dialog-initial-focus x-data x-on:click="$dispatch('close-ui-dialog', 'manage-pr-suppliers')">{{ __('purchasing.copy.cancel') }}</x-ui.button>
            @if($invitableSuppliers->isNotEmpty())
                <x-ui.button type="submit" form="add-pr-suppliers-form">
                    <x-ui.icon name="user-plus" size="sm" />
                    <span>{{ __('purchasing.copy.invitation_add_selected') }}</span>
                </x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.dialog>
@endif

@if($canCancelPr)
    <x-ui.dialog
        name="cancel-pr-dialog"
        maxWidth="lg"
        :show="$errors->has('cancellation_reason')"
        :title="__('purchasing.copy.cancel_pr_title')"
        :description="__('purchasing.copy.cancel_pr_description', ['pr_number' => $pr->pr_number ?? '-'])"
    >
        <div
            x-data="{
                reason: @js(old('cancellation_reason', '')),
                touched: @js($errors->has('cancellation_reason')),
                serverError: @js($errors->first('cancellation_reason', '')),
                get hasClientError() {
                    return this.touched && this.reason.trim().length < 5;
                },
                get hasError() {
                    return Boolean(this.serverError) || this.hasClientError;
                },
                get errorText() {
                    if (this.serverError) return this.serverError;
                    if (this.hasClientError) return @js(__('purchasing.copy.cancellation_reason_required'));
                    return '';
                },
                validateBeforeSubmit(event) {
                    this.touched = true;
                    if (this.reason.trim().length < 5) {
                        event.preventDefault();
                        this.$nextTick(() => this.$refs.reasonInput?.focus());
                    }
                },
            }"
        >
            <x-ui.alert tone="warning" class="tw:mb-4">
                {{ __('purchasing.copy.cancel_pr_warning') }}
            </x-ui.alert>

            <form
                id="cancel-pr-form"
                action="{{ route('purchasing.requisitions.cancel', $pr) }}"
                method="POST"
                data-async-submit
                x-on:submit="validateBeforeSubmit($event)"
            >
                @csrf
                <input type="hidden" name="return_url" value="{{ \App\Support\PurchasingNavigation::currentUrlForReturn() }}">
                <div class="tw:grid tw:gap-1.5">
                    <label for="pr-cancellation-reason" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('purchasing.copy.cancellation_reason') }} <span class="tw:text-error" aria-hidden="true">*</span>
                    </label>
                    <textarea
                        id="pr-cancellation-reason"
                        x-ref="reasonInput"
                        name="cancellation_reason"
                        rows="3"
                        required
                        minlength="5"
                        maxlength="1000"
                        x-model="reason"
                        x-on:blur="touched = true"
                        x-on:input="serverError = ''"
                        x-bind:aria-invalid="hasError ? 'true' : 'false'"
                        x-bind:aria-describedby="hasError ? 'pr-cancellation-reason-hint pr-cancellation-reason-error' : 'pr-cancellation-reason-hint'"
                        placeholder="{{ __('purchasing.copy.cancellation_reason_placeholder') }}"
                        class="ui-textarea"
                        x-bind:class="hasError ? 'is-invalid' : ''"
                    ></textarea>
                    <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:text-ui-xs tw:text-on-surface-variant">
                        <span id="pr-cancellation-reason-hint">{{ __('purchasing.copy.cancellation_reason_hint') }}</span>
                        <span class="ui-tabular-nums" x-text="`${reason.length}/1000`">0/1000</span>
                    </div>
                    <p
                        id="pr-cancellation-reason-error"
                        class="tw:m-0 tw:min-h-[1.25rem] tw:text-ui-xs tw:font-semibold tw:text-error"
                        x-show="hasError"
                        x-cloak
                        x-text="errorText"
                        aria-live="polite"
                    ></p>
                </div>
            </form>
        </div>

        <x-slot:actions>
            <x-ui.button type="button" variant="outline" data-dialog-initial-focus x-data x-on:click="$dispatch('close-ui-dialog', 'cancel-pr-dialog')">
                {{ __('purchasing.copy.keep_pr') }}
            </x-ui.button>
            <x-ui.button type="submit" form="cancel-pr-form" variant="danger">
                <x-ui.icon name="x-circle" size="sm" />
                <span>{{ __('purchasing.copy.cancel_pr_confirm') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.dialog>
@endif
@endsection

@push('scripts')
<script>
    document.addEventListener('click', function(event) {
        const btn = event.target instanceof Element ? event.target.closest('.btn-submit') : null;
        if (!btn) return;
        const form = btn.closest('form');
        if (!form) return;

        AdasiAlert.confirm({
            title: @json(__('purchasing.copy.submit_requisition')),
            text: @json(__('purchasing.copy.status_will_change_to_submitted_and_cannot_be_edited_anymore')),
            confirmText: @json(__('purchasing.copy.yes_submit')),
            cancelText: @json(__('purchasing.copy.cancel'))
        }).then((result) => {
            if (result.isConfirmed) {
                window.AdasiButton?.startLoading(btn);
                form.submit();
            }
        });
    });
</script>
@endpush
