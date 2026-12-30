{{-- Import Supplier bottom worklist pane: fixed 3-tab queues under the splitter. --}}
@php
    $defaultTab = $prBelumRespons->isNotEmpty() ? 'supplierQueueQuotations' : 'supplierQueueOrders';
@endphp

<div class="ui-infor-queues">
    <x-ui.tab-list
        :label="__('dashboard.infor.supplier_import.queues_label')"
        :active="$defaultTab"
        :tabs="[
            ['id' => 'supplierQueueQuotations', 'label' => __('dashboard.infor.supplier_import.tab_quotations'), 'icon' => 'clock', 'count' => $prBelumRespons->count(), 'tone' => 'warning'],
            ['id' => 'supplierQueueOrders', 'label' => __('dashboard.infor.supplier_import.tab_orders'), 'icon' => 'receipt', 'count' => $poTerbaru->count()],
            ['id' => 'supplierQueueUpdates', 'label' => __('dashboard.infor.supplier_import.tab_updates'), 'icon' => 'megaphone', 'count' => $announcements->count()],
        ]"
    />

    <div class="tab-content">
        <div @class(['tab-pane ui-infor-queues__pane', 'active' => $defaultTab === 'supplierQueueQuotations']) id="supplierQueueQuotations" role="tabpanel" aria-labelledby="supplierQueueQuotations-tab" tabindex="0" @if($defaultTab !== 'supplierQueueQuotations') hidden @endif>
            <x-ui.data-table
                :title="__('supplier.copy.action_required_requisitions_awaiting_quotation')"
                :description="__('supplier.copy.open_procurement_opportunities_from_adasi_purchasing_available_for_your_bid')"
                :empty="$prBelumRespons->isEmpty()"
            >
                <x-slot:toolbar>
                    <x-ui.button :href="route('supplier.quotations.index')" variant="outline" size="sm">
                        <span>{{ __('supplier.copy.view_all_requisitions') }}</span>
                        <x-ui.icon name="arrow-right" size="sm" />
                    </x-ui.button>
                </x-slot:toolbar>

                <x-slot:emptyState>
                    <x-ui.empty-state
                        icon="check-circle"
                        :title="__('supplier.copy.all_caught_up')"
                        :description="__('supplier.copy.you_have_responded_to_all_open_requisitions_in_the_active_periods')"
                    />
                </x-slot:emptyState>

                <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('supplier.copy.pr_number') }}</th>
                            <th scope="col">{{ __('supplier.copy.period') }}</th>
                            <th scope="col" class="tw:text-center">{{ __('supplier.copy.items') }}</th>
                            <th scope="col">{{ __('supplier.copy.date_issued') }}</th>
                            <th scope="col">{{ __('procurement.deadline.label') }}</th>
                            <th scope="col" class="tw:text-end" style="width: 140px;">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($prBelumRespons as $pr)
                            <tr>
                                <td class="tw:font-bold tw:text-primary ui-tabular-nums">{{ $pr->pr_number ?? '-' }}</td>
                                <td class="tw:font-semibold tw:text-on-surface">{{ $pr->period?->display_label ?? $pr->period?->name ?? '-' }}</td>
                                <td class="tw:text-center tw:font-semibold ui-tabular-nums">{{ trans_choice('purchasing.copy.item_count', $pr->items->count(), ['count' => $pr->items->count()]) }}</td>
                                <td class="tw:text-on-surface-variant ui-tabular-nums">{{ $regionalFormatter->timestamp($pr->created_at, 'date') }}</td>
                                <td><x-procurement.quotation-deadline :pr="$pr" /></td>
                                <td class="tw:text-end">
                                    <x-ui.button :href="route('supplier.quotations.create', $pr)" size="sm">
                                        <x-ui.icon name="square-pen" size="sm" />
                                        <span>{{ __('supplier.copy.quote_price') }}</span>
                                    </x-ui.button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <x-slot:cards>
                    @foreach($prBelumRespons as $pr)
                        <x-ui.mobile-card :title="$pr->pr_number ?? '-'" :subtitle="$pr->period?->display_label ?? $pr->period?->name ?? '-'">
                            <x-ui.mobile-card-row :label="__('supplier.copy.items')">
                                {{ trans_choice('purchasing.copy.item_count', $pr->items->count(), ['count' => $pr->items->count()]) }}
                            </x-ui.mobile-card-row>
                            <x-ui.mobile-card-row :label="__('supplier.copy.date_issued')">
                                {{ $regionalFormatter->timestamp($pr->created_at, 'date') }}
                            </x-ui.mobile-card-row>
                            <x-ui.mobile-card-row :label="__('procurement.deadline.label')">
                                <x-procurement.quotation-deadline :pr="$pr" />
                            </x-ui.mobile-card-row>
                            <x-slot:actions>
                                <x-ui.button :href="route('supplier.quotations.create', $pr)" size="sm" class="tw:w-full tw:justify-center tw:min-h-11">
                                    <x-ui.icon name="square-pen" size="sm" />
                                    <span>{{ __('supplier.copy.quote_price') }}</span>
                                </x-ui.button>
                            </x-slot:actions>
                        </x-ui.mobile-card>
                    @endforeach
                </x-slot:cards>
            </x-ui.data-table>
        </div>

        <div @class(['tab-pane ui-infor-queues__pane', 'active' => $defaultTab === 'supplierQueueOrders']) id="supplierQueueOrders" role="tabpanel" aria-labelledby="supplierQueueOrders-tab" tabindex="0" @if($defaultTab !== 'supplierQueueOrders') hidden @endif>
            <x-ui.data-table
                :title="__('supplier.copy.latest_purchase_orders')"
                :description="__('supplier.copy.active_orders_and_recent_deliveries_issued_to_your_supplier_account')"
                :empty="$poTerbaru->isEmpty()"
            >
                <x-slot:toolbar>
                    <x-ui.button :href="route('supplier.purchase-orders.index')" variant="outline" size="sm">
                        <span>{{ __('supplier.copy.all_pos') }}</span>
                        <x-ui.icon name="arrow-right" size="sm" />
                    </x-ui.button>
                </x-slot:toolbar>

                <x-slot:emptyState>
                    <x-ui.empty-state
                        icon="receipt"
                        :title="__('supplier.copy.no_purchase_orders_yet')"
                        :description="__('supplier.copy.purchase_orders_will_appear_here_once_your_quotations_are_accepted_by_purchasing')"
                    />
                </x-slot:emptyState>

                <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('supplier.copy.po_number') }}</th>
                            <th scope="col">{{ __('supplier.copy.period') }}</th>
                            <th scope="col">{{ __('supplier.copy.status') }}</th>
                            <th scope="col">{{ __('supplier.copy.po_date') }}</th>
                            <th scope="col" class="tw:text-end" style="width: 130px;">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($poTerbaru as $po)
                            @php
                                $pendingClaim = $po->materialClaims->where('status', 'pending')->sortByDesc('created_at')->first();
                                $latestClaim = $po->materialClaims->sortByDesc('created_at')->first();
                            @endphp
                            <tr>
                                <td class="tw:font-bold tw:text-on-surface ui-tabular-nums">{{ $po->po_number }}</td>
                                <td class="tw:text-on-surface-variant">{{ $po->quotations->map(fn ($q) => optional(optional($q->purchaseRequisition)->period)->display_label)->filter()->first() ?? '-' }}</td>
                                <td><x-status-badge type="po" :status="$po->status" :is-overdue="$po->is_overdue" /></td>
                                <td class="tw:text-on-surface-variant ui-tabular-nums">{{ $regionalFormatter->timestamp($po->created_at, 'date') }}</td>
                                <td class="tw:text-end">
                                    <div class="tw:inline-flex tw:gap-1 tw:justify-end tw:items-center">
                                        @if($pendingClaim)
                                            <x-ui.icon-button :href="route('supplier.claims.show', $pendingClaim)" icon="reply" :label="__('supplier.copy.respond_to_ng_claim')" variant="danger-outline" size="sm" />
                                        @elseif($latestClaim)
                                            <x-ui.icon-button :href="route('supplier.claims.show', $latestClaim)" icon="octagon-alert" :label="__('supplier.copy.view_claim')" variant="danger-outline" size="sm" />
                                        @endif
                                        <x-ui.row-action :href="route('supplier.purchase-orders.show', $po)" :context="$po->po_number" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <x-slot:cards>
                    @foreach($poTerbaru as $po)
                        @php
                            $pendingClaim = $po->materialClaims->where('status', 'pending')->sortByDesc('created_at')->first();
                            $latestClaim = $po->materialClaims->sortByDesc('created_at')->first();
                        @endphp
                        <x-ui.mobile-card :title="$po->po_number" :subtitle="$po->quotations->map(fn ($q) => optional(optional($q->purchaseRequisition)->period)->display_label)->filter()->first() ?? '-'">
                            <x-slot:statusSlot>
                                <x-status-badge type="po" :status="$po->status" :is-overdue="$po->is_overdue" />
                            </x-slot:statusSlot>
                            <x-ui.mobile-card-row :label="__('supplier.copy.po_date')" :fullWidth="true">
                                {{ $regionalFormatter->timestamp($po->created_at, 'date') }}
                            </x-ui.mobile-card-row>
                            <x-slot:actions>
                                @if($pendingClaim)
                                    <x-ui.button :href="route('supplier.claims.show', $pendingClaim)" variant="danger" size="sm" class="tw:w-full tw:justify-center tw:min-h-11">
                                        <x-ui.icon name="reply" size="sm" />
                                        <span>{{ __('supplier.copy.respond_to_ng_claim') }}</span>
                                    </x-ui.button>
                                @elseif($latestClaim)
                                    <x-ui.button :href="route('supplier.claims.show', $latestClaim)" variant="danger" size="sm" class="tw:w-full tw:justify-center tw:min-h-11">
                                        <x-ui.icon name="octagon-alert" size="sm" />
                                        <span>{{ __('supplier.copy.view_claim') }}</span>
                                    </x-ui.button>
                                @endif
                                <x-ui.row-action :href="route('supplier.purchase-orders.show', $po)" :context="$po->po_number" class="tw:w-full tw:min-h-11" />
                            </x-slot:actions>
                        </x-ui.mobile-card>
                    @endforeach
                </x-slot:cards>
            </x-ui.data-table>
        </div>

        <div class="tab-pane ui-infor-queues__pane" id="supplierQueueUpdates" role="tabpanel" aria-labelledby="supplierQueueUpdates-tab" tabindex="0" hidden>
            <div class="tw:grid tw:gap-4 tw:lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)] tw:p-3">
                <x-ui.card :title="__('supplier.copy.adasi_announcements')" padding="none">
                    <div class="tw:divide-y tw:divide-outline-variant">
                        @forelse($announcements as $ann)
                            <div class="tw:p-3">
                                <h3 class="tw:m-0 tw:mb-1 tw:font-bold tw:text-ui-sm">
                                    <a href="{{ route('supplier.announcements.show', $ann->id) }}" class="tw:no-underline tw:text-on-surface tw:hover:text-primary">
                                        {{ $ann->title }}
                                    </a>
                                </h3>
                                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mb-1.5">{{ Str::limit($ann->content, 110) }}</div>
                                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:flex tw:items-center tw:gap-1">
                                    <x-ui.icon name="clock" size="xs" />
                                    <span>{{ $ann->published_at?->diffForHumans() ?? '-' }}</span>
                                </div>
                            </div>
                        @empty
                            <div class="tw:p-4 tw:text-center tw:text-on-surface-variant tw:text-ui-xs">
                                {{ __('supplier.copy.no_announcements_published_yet') }}
                            </div>
                        @endforelse
                    </div>
                    @if($announcements->count() > 0)
                        <x-slot:footer>
                            <x-ui.button :href="route('supplier.announcements.index')" variant="outline" size="sm" class="tw:w-full">
                                <span>{{ __('supplier.copy.view_all_announcements') }}</span>
                                <x-ui.icon name="arrow-right" size="sm" />
                            </x-ui.button>
                        </x-slot:footer>
                    @endif
                </x-ui.card>

                <x-ui.card :title="__('supplier.copy.purchasing_support')">
                    <p class="tw:text-on-surface-variant tw:text-ui-xs tw:mb-3">
                        {{ __('supplier.copy.have_questions_about_procurement_specifications_schedules_or_technical_tolerances_connect_with_the_a') }}
                    </p>
                    <x-ui.button :href="route('supplier.conversations.index')" variant="outline" size="sm" class="tw:w-full">
                        <x-ui.icon name="message-square" size="sm" />
                        <span>{{ __('supplier.copy.open_negotiations') }}</span>
                    </x-ui.button>
                </x-ui.card>
            </div>
        </div>
    </div>
</div>
