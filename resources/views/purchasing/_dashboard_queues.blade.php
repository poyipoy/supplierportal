{{-- Purchasing bottom worklist pane: fixed 4-tab operational queues under the horizontal splitter. --}}
@php
    $totalActionRequired = (int) collect($operationalChecks)->sum('count');
    $ackCount = ($pendingPoAcknowledgements ?? collect())->count();
    $defaultTab = $totalActionRequired > 0 ? 'purchasingQueueExceptions' : 'purchasingQueueArrivals';
@endphp

<div class="ui-infor-queues">
    <x-ui.tab-list
        :label="__('dashboard.infor.purchasing.queues_label')"
        :active="$defaultTab"
        :tabs="[
            ['id' => 'purchasingQueueExceptions', 'label' => __('dashboard.infor.purchasing.tab_exceptions'), 'icon' => 'alert-triangle', 'count' => $totalActionRequired, 'tone' => 'warning'],
            ['id' => 'purchasingQueueArrivals', 'label' => __('dashboard.infor.purchasing.tab_arrivals'), 'icon' => 'truck', 'count' => $poTerdekat->count()],
            ['id' => 'purchasingQueueAcknowledgements', 'label' => __('dashboard.infor.purchasing.tab_acknowledgements'), 'icon' => 'check-circle', 'count' => $ackCount, 'tone' => 'warning'],
            ['id' => 'purchasingQueueRequisitions', 'label' => __('dashboard.infor.purchasing.tab_requisitions'), 'icon' => 'clipboard-list', 'count' => $prTerbaru->count()],
        ]"
    />

    <div class="tab-content">
        <div @class(['tab-pane ui-infor-queues__pane', 'active' => $defaultTab === 'purchasingQueueExceptions']) id="purchasingQueueExceptions" role="tabpanel" aria-labelledby="purchasingQueueExceptions-tab" tabindex="0" @if($defaultTab !== 'purchasingQueueExceptions') hidden @endif>
            <x-ui.data-table
                :title="__('purchasing.copy.operational_action_queue')"
                :description="__('dashboard.infor.purchasing.group_exceptions_help')"
            >
                <x-slot:toolbar>
                    @if($totalActionRequired > 0)
                        <x-ui.status-chip tone="warning" class="ui-tabular-nums">
                            {{ trans_choice('purchasing.summary.actions_required', $totalActionRequired, ['count' => $totalActionRequired]) }}
                        </x-ui.status-chip>
                    @else
                        <x-ui.status-chip tone="success">{{ __('purchasing.copy.no_items_require_action') }}</x-ui.status-chip>
                    @endif
                </x-slot:toolbar>

                <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 op-queue-table tw:text-ui-sm">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('purchasing.copy.operational_checklist_item') }}</th>
                            <th scope="col" class="tw:w-40 tw:text-center">{{ __('purchasing.copy.count_severity') }}</th>
                            <th scope="col">{{ __('purchasing.copy.description_workflow_impact') }}</th>
                            <th scope="col" class="tw:w-32 tw:text-end">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($operationalChecks as $check)
                            @php
                                $checkTone = $check['class'] === 'danger' ? 'error' : ($check['class'] === 'warning' ? 'warning' : ($check['class'] === 'success' ? 'success' : 'info'));
                                $checkIconClass = $checkTone === 'error' ? 'tw:text-error' : ($checkTone === 'warning' ? 'tw:text-warning' : ($checkTone === 'success' ? 'tw:text-success' : 'tw:text-primary'));
                            @endphp
                            <tr>
                                <td>
                                    <div class="tw:flex tw:items-center tw:gap-2.5">
                                        <x-ui.icon :name="$check['icon']" size="md" class="{{ $checkIconClass }} tw:shrink-0" />
                                        <span class="tw:font-bold tw:text-on-surface">{{ $check['label'] }}</span>
                                    </div>
                                </td>
                                <td class="tw:text-center">
                                    @if($check['count'] > 0)
                                        <span class="ui-status-chip ui-status-chip--{{ $checkTone }} ui-tabular-nums">
                                            {{ trans_choice('purchasing.summary.pending_count', $check['count'], ['count' => $check['count']]) }}
                                        </span>
                                    @else
                                        <span class="ui-status-chip ui-status-chip--neutral ui-tabular-nums">
                                            {{ __('purchasing.copy.0_safe') }}
                                        </span>
                                    @endif
                                </td>
                                <td class="tw:text-on-surface-variant tw:text-ui-xs">{{ $check['description'] }}</td>
                                <td class="tw:text-end">
                                    <x-ui.row-action
                                        :href="$check['url']"
                                        :tone="$check['count'] > 0 ? 'primary' : 'neutral'"
                                        :label="__('purchasing.copy.review')"
                                        :context="$check['label']"
                                    />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <x-slot:cards>
                    @foreach($operationalChecks as $check)
                        @php
                            $checkTone = $check['class'] === 'danger' ? 'error' : ($check['class'] === 'warning' ? 'warning' : ($check['class'] === 'success' ? 'success' : 'info'));
                        @endphp
                        <x-ui.mobile-card :title="$check['label']" :subtitle="$check['description'] ?? null">
                            <x-slot:statusSlot>
                                @if($check['count'] > 0)
                                    <x-ui.status-chip :tone="$checkTone" class="ui-tabular-nums">
                                        {{ trans_choice('purchasing.summary.pending_count', $check['count'], ['count' => $check['count']]) }}
                                    </x-ui.status-chip>
                                @else
                                    <x-ui.status-chip tone="neutral" class="ui-tabular-nums">{{ __('purchasing.copy.0_safe') }}</x-ui.status-chip>
                                @endif
                            </x-slot:statusSlot>
                            <x-slot:actions>
                                <x-ui.row-action
                                    :href="$check['url']"
                                    :tone="$check['count'] > 0 ? 'primary' : 'neutral'"
                                    :label="__('purchasing.copy.review')"
                                    :context="$check['label']"
                                    class="tw:w-full tw:min-h-11"
                                />
                            </x-slot:actions>
                        </x-ui.mobile-card>
                    @endforeach
                </x-slot:cards>
            </x-ui.data-table>
        </div>

        <div @class(['tab-pane ui-infor-queues__pane', 'active' => $defaultTab === 'purchasingQueueArrivals']) id="purchasingQueueArrivals" role="tabpanel" aria-labelledby="purchasingQueueArrivals-tab" tabindex="0" @if($defaultTab !== 'purchasingQueueArrivals') hidden @endif>
            <x-ui.data-table :title="__('purchasing.copy.upcoming_po_arrivals')" :description="__('purchasing.copy.active_orders_with_closest_estimated_arrival_dates')">
                <x-slot:toolbar>
                    <x-ui.button :href="route('purchasing.purchase-orders.index')" variant="outline" size="sm">
                        <span>{{ __('purchasing.copy.view_all_po') }}</span>
                        <x-ui.icon name="arrow-right" size="sm" />
                    </x-ui.button>
                </x-slot:toolbar>
                <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-sm">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('purchasing.copy.po_no') }}</th>
                            <th scope="col">{{ __('purchasing.copy.supplier') }}</th>
                            <th scope="col">{{ __('purchasing.copy.estimated_arrival') }}</th>
                            <th scope="col">{{ __('purchasing.copy.status') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($poTerdekat as $po)
                            <tr>
                                <td class="tw:font-bold tw:text-on-surface ui-tabular-nums">{{ $po->po_number }}</td>
                                <td>{{ $po->supplier?->name ?? '-' }}</td>
                                <td class="ui-tabular-nums">{{ $regionalFormatter->date($po->estimated_arrival, 'human') }}</td>
                                <td><x-status-badge type="po" :status="$po->status" :is-overdue="$po->is_overdue ?? false" /></td>
                                <td class="tw:text-end">
                                    <x-ui.row-action
                                        :href="\App\Support\PurchasingNavigation::toRoute('purchasing.purchase-orders.show', $po)"
                                        :context="$po->po_number"
                                    />
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="tw:text-center tw:text-on-surface-variant tw:py-4">{{ __('purchasing.copy.no_active_upcoming_purchase_orders') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </x-ui.data-table>
        </div>

        <div class="tab-pane ui-infor-queues__pane" id="purchasingQueueAcknowledgements" role="tabpanel" aria-labelledby="purchasingQueueAcknowledgements-tab" tabindex="0" hidden>
            <x-ui.data-table
                :title="__('dashboard.widgets.po_acknowledgement_queue')"
                :description="__('purchasing.po_ack.queue_description')"
                :empty="($pendingPoAcknowledgements ?? collect())->isEmpty()"
            >
                <x-slot:emptyState>
                    <x-ui.empty-state
                        icon="check-circle"
                        :title="__('purchasing.po_ack.queue_empty_title')"
                        :description="__('purchasing.po_ack.queue_empty_description')"
                    />
                </x-slot:emptyState>

                <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('purchasing.copy.po_no') }}</th>
                            <th scope="col">{{ __('purchasing.copy.supplier') }}</th>
                            <th scope="col">{{ __('purchasing.po_ack.title') }}</th>
                            <th scope="col">{{ __('purchasing.po_ack.promised_date') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($pendingPoAcknowledgements ?? [] as $ackPo)
                            @php $ackStatus = $ackPo->acknowledgementStatusEnum(); @endphp
                            <tr>
                                <td class="ui-tabular-nums tw:font-semibold">{{ $ackPo->po_number }}</td>
                                <td>{{ $ackPo->supplier?->name ?? '-' }}</td>
                                <td><x-ui.status-chip :tone="$ackStatus->tone()">{{ $ackStatus->label() }}</x-ui.status-chip></td>
                                <td class="ui-tabular-nums">{{ $ackPo->supplier_promised_date ? $regionalFormatter->date($ackPo->supplier_promised_date) : '-' }}</td>
                                <td class="tw:text-end">
                                    <x-ui.row-action
                                        :href="route('purchasing.purchase-orders.show', $ackPo)"
                                        :label="__('purchasing.copy.review')"
                                        :context="$ackPo->po_number"
                                    />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-ui.data-table>
        </div>

        <div class="tab-pane ui-infor-queues__pane" id="purchasingQueueRequisitions" role="tabpanel" aria-labelledby="purchasingQueueRequisitions-tab" tabindex="0" hidden>
            <x-ui.data-table :title="__('purchasing.copy.recent_requisitions')" :description="__('purchasing.copy.most_recently_created_purchase_requisitions')">
                <x-slot:toolbar>
                    <x-ui.button :href="route('purchasing.requisitions.index')" variant="outline" size="sm">
                        <span>{{ __('purchasing.copy.view_all') }}</span>
                        <x-ui.icon name="arrow-right" size="sm" />
                    </x-ui.button>
                </x-slot:toolbar>
                <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-sm">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('purchasing.copy.pr_no') }}</th>
                            <th scope="col">{{ __('purchasing.copy.period') }}</th>
                            <th scope="col">{{ __('purchasing.copy.status') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($prTerbaru as $pr)
                            <tr>
                                <td class="tw:font-bold tw:text-on-surface ui-tabular-nums">{{ $pr->pr_number ?? __('purchasing.copy.draft') }}</td>
                                <td>{{ $pr->period?->display_label ?? $pr->period?->name ?? '-' }}</td>
                                <td><x-status-badge type="pr" :status="$pr->status" /></td>
                                <td class="tw:text-end">
                                    <x-ui.row-action
                                        :href="\App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.show', $pr)"
                                        :context="$pr->pr_number ?? __('purchasing.copy.draft')"
                                    />
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="tw:text-center tw:text-on-surface-variant tw:py-4">{{ __('purchasing.copy.no_requisition_records_available') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </x-ui.data-table>
        </div>
    </div>
</div>
