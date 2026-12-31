{{--
    Multi-event nominative data, UPD expense lines, shortfall link, and Advance Payment settlement panel for a claim detail page.
    @param GaClaim     $claim
    @param string|null $extrasSection        'lines' (UPD + nominative) or 'settlement'; null renders both
    @param string|null $settleUrl            settlement form (when the viewer may settle)
    @param string|null $verifyUrl            Finance verification endpoint
    @param string|null $nominativePrintUrl   voucher print route for settled Entertainment Advance (?format=nominative)
    @param string|null $shortfallShowUrl     detail page route for the linked shortfall claim (optional)
    @param string|null $shortfallPrintUrl    voucher print route for the linked shortfall claim (optional)
--}}
@php
    use App\Models\GaAdvanceSettlement;
    use App\Models\GaClaim;
    use App\Support\Money;
    use App\Support\Pdf\UpdClaimPdf;
    use App\Support\StatusHelper;

    $claim->loadMissing([
        'entertainmentDetails.relations',
        'updItems',
        'gaEditor:id,name',
        'advanceClaim.entertainmentDetails.relations',
        'advanceSettlement.documents',
        'advanceSettlement.histories.actor',
        'advanceSettlement.gaEditor:id,name',
        'advanceSettlement.shortfallClaim.paymentVoucher',
    ]);
    // Optional: render one half only, so record pages can put lines and settlement in separate tabs.
    $extrasSection = $extrasSection ?? null;
    $details = $claim->resolvedEntertainmentDetails();
    $updItems = $claim->updItems;
    $settlement = $claim->advanceSettlement;
    $state = $claim->advanceState();
    $fmt = $regionalFormatter;
    $money = fn ($v) => $v === null ? '-' : 'Rp '.$fmt->money((string) $v, 2);

    $eventsTotal = Money::ZERO;
    foreach ($details as $eventItem) {
        $eventsTotal = Money::add($eventsTotal, Money::normalize((string) ($eventItem->amount ?? '0')));
    }
    $updTotal = Money::ZERO;
    foreach ($updItems as $updLine) {
        $updTotal = Money::add($updTotal, Money::normalize((string) ($updLine->amount ?? '0')));
    }
    $canPrintAdvanceNominative = $claim->isAdvanceRequest()
        && $claim->advance_category === GaClaim::ADVANCE_ENTERTAINMENT
        && $details->isNotEmpty()
        && $claim->paymentVoucher !== null
        && ! empty($nominativePrintUrl);
@endphp

@if($extrasSection !== 'settlement')
@if($claim->isUpd() || $updItems->isNotEmpty())
    <x-ui.card :title="__('ga.upd.detail_title')">
        <div class="tw:grid tw:gap-3">
            <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:sm:grid-cols-3 tw:gap-3 tw:text-ui-xs">
                <div>
                    <dt class="tw:text-on-surface-variant">{{ __('ga.upd.period') }}</dt>
                    <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ UpdClaimPdf::formatPeriod($claim->upd_period ?? $claim->claim_date?->format('Y-m')) }}</dd>
                </div>
                <div>
                    <dt class="tw:text-on-surface-variant">{{ __('ga.upd.npk') }}</dt>
                    <dd class="tw:m-0 tw:font-semibold ui-tabular-nums tw:text-on-surface">{{ $claim->upd_npk ?: ($claim->employee?->npk ?: '-') }}</dd>
                </div>
                <div>
                    <dt class="tw:text-on-surface-variant">{{ __('ga.upd.total_label') }}</dt>
                    <dd class="tw:m-0 tw:font-bold ui-tabular-nums tw:text-primary">{{ $money($updItems->isNotEmpty() ? $updTotal : $claim->amount) }}</dd>
                </div>
            </dl>

            @if($updItems->isNotEmpty())
                <div
                    tabindex="0"
                    role="region"
                    aria-labelledby="claim-upd-lines-caption"
                    class="ui-focus-ring tw:overflow-x-auto tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface"
                >
                    <table class="ui-table ui-table--sm ui-table--hover tw:w-full tw:m-0 tw:text-ui-xs">
                        <caption id="claim-upd-lines-caption" class="tw:sr-only">{{ __('ga.upd.detail_title') }}</caption>
                        <thead>
                            <tr class="tw:text-left tw:text-on-surface-variant tw:bg-surface-low">
                                <th scope="col" class="tw:px-2.5 tw:py-2 tw:whitespace-nowrap">{{ __('ga.upd.col_date') }}</th>
                                <th scope="col" class="tw:px-2.5 tw:py-2">{{ __('ga.upd.col_claim') }}</th>
                                <th scope="col" class="tw:px-2.5 tw:py-2">{{ __('ga.upd.col_destination') }}</th>
                                <th scope="col" class="tw:px-2.5 tw:py-2 tw:text-center">{{ __('ga.upd.col_eligibility') }}</th>
                                <th scope="col" class="tw:px-2.5 tw:py-2 tw:text-end tw:whitespace-nowrap">{{ __('ga.upd.col_km_before') }}</th>
                                <th scope="col" class="tw:px-2.5 tw:py-2 tw:text-end tw:whitespace-nowrap">{{ __('ga.upd.col_km_after') }}</th>
                                <th scope="col" class="tw:px-2.5 tw:py-2 tw:text-end tw:whitespace-nowrap">{{ __('ga.upd.col_km_net') }}</th>
                                <th scope="col" class="tw:px-2.5 tw:py-2 tw:text-end tw:whitespace-nowrap">{{ __('ga.upd.col_km_net_computed') }}</th>
                                <th scope="col" class="tw:px-2.5 tw:py-2 tw:text-end tw:whitespace-nowrap">{{ __('ga.upd.col_amount') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($updItems as $updLine)
                                @php $computedKm = $updLine->computedNetKm(); @endphp
                                <tr class="tw:border-t tw:border-outline-variant">
                                    <td class="tw:px-2.5 tw:py-1.5 tw:whitespace-nowrap ui-tabular-nums">{{ $updLine->item_date ? $fmt->date($updLine->item_date) : '-' }}</td>
                                    <td class="tw:px-2.5 tw:py-1.5 tw:font-semibold tw:text-on-surface">
                                        <div>{{ $updLine->claim_description }}</div>
                                        @if(filled($updLine->km_over_60))
                                            <div class="tw:text-ui-xs tw:font-normal tw:text-on-surface-variant">
                                                {{ __('ga.upd.col_km60_legacy') }}: {{ $updLine->km_over_60 }}
                                            </div>
                                        @endif
                                    </td>
                                    <td class="tw:px-2.5 tw:py-1.5 tw:text-on-surface-variant">{{ $updLine->destination ?: '-' }}</td>
                                    <td class="tw:px-2.5 tw:py-1.5 tw:text-center">{{ $updLine->eligibility_code }}</td>
                                    <td class="tw:px-2.5 tw:py-1.5 tw:text-end ui-tabular-nums">{{ $updLine->km_before !== null ? $fmt->money((string) $updLine->km_before, 2) : '-' }}</td>
                                    <td class="tw:px-2.5 tw:py-1.5 tw:text-end ui-tabular-nums">{{ $updLine->km_after !== null ? $fmt->money((string) $updLine->km_after, 2) : '-' }}</td>
                                    <td class="tw:px-2.5 tw:py-1.5 tw:text-end ui-tabular-nums">{{ $updLine->km_net !== null ? $fmt->money((string) $updLine->km_net, 2) : '-' }}</td>
                                    <td class="tw:px-2.5 tw:py-1.5 tw:text-end ui-tabular-nums tw:font-semibold tw:text-on-surface">{{ $computedKm !== null ? $fmt->money($computedKm, 2) : '-' }}</td>
                                    <td class="tw:px-2.5 tw:py-1.5 tw:text-end ui-tabular-nums tw:font-semibold tw:text-on-surface">{{ $money($updLine->amount) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="tw:border-t tw:border-outline-strong tw:bg-surface-container">
                                <th scope="row" colspan="8" class="tw:px-2.5 tw:py-2 tw:text-left tw:font-bold tw:text-on-surface">{{ __('ga.upd.total_label') }}</th>
                                <td class="tw:px-2.5 tw:py-2 tw:text-end ui-tabular-nums tw:font-bold tw:text-primary">{{ $money($updTotal) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </div>
    </x-ui.card>
@endif

@if($claim->isEntertainmentSales() || $details->isNotEmpty())
    <x-ui.card :title="__('ga.entertainment.detail_title')">
        @if($canPrintAdvanceNominative)
            <x-slot:actions>
                <x-payment.branch-header-picker
                    mode="print-toolbar"
                    :selected="$claim->resolvedCompanyBranch()"
                    :print-url="$nominativePrintUrl"
                    :download-url="$nominativePrintUrl"
                    format="nominative"
                    :print-label="__('ga.entertainment.print_nominative_pdf')"
                    print-variant="outline-primary"
                    id-prefix="advance-nominative-branch"
                />
            </x-slot:actions>
        @endif

        @if($details->isNotEmpty())
            <div class="tw:grid tw:gap-4">
                @foreach($details as $eventIdx => $detail)
                    <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3.5 tw:grid tw:gap-3">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:border-outline-variant tw:pb-2">
                            <span class="tw:text-ui-xs tw:font-bold tw:text-on-surface">
                                {{ __('ga.entertainment.event_heading', ['index' => $eventIdx + 1]) }}
                            </span>
                            <span class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-primary">
                                {{ $money($detail->amount) }}
                            </span>
                        </div>

                        <dl class="tw:m-0 tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-3 tw:text-ui-xs">
                            <div>
                                <dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.given_on') }}</dt>
                                <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $fmt->date($detail->given_on) }}</dd>
                            </div>
                            <div>
                                <dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.type') }}</dt>
                                <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $detail->typeDisplay() }}</dd>
                            </div>
                            <div>
                                <dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.total_person') }}</dt>
                                <dd class="tw:m-0 tw:font-semibold ui-tabular-nums tw:text-on-surface">{{ $detail->total_person ?? max(1, $detail->relations->count()) }}</dd>
                            </div>
                            <div>
                                <dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.venue_name') }}</dt>
                                <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $detail->venue_name }}</dd>
                            </div>
                            <div class="tw:sm:col-span-2">
                                <dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.venue_address') }}</dt>
                                <dd class="tw:m-0 tw:text-on-surface">{{ $detail->venue_address }}</dd>
                            </div>
                            @if($detail->business_purpose && $detail->business_purpose !== $claim->description)
                                <div class="tw:sm:col-span-3">
                                    <dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.business_purpose') }}</dt>
                                    <dd class="tw:m-0 tw:text-on-surface">{{ $detail->business_purpose }}</dd>
                                </div>
                            @endif
                        </dl>

                        <div
                            tabindex="0"
                            role="region"
                            aria-labelledby="claim-ent-rel-caption-{{ $eventIdx }}"
                            class="ui-focus-ring tw:overflow-x-auto tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface"
                        >
                            <table class="ui-table ui-table--sm ui-table--hover tw:w-full tw:m-0 tw:text-ui-xs">
                                <caption id="claim-ent-rel-caption-{{ $eventIdx }}" class="tw:sr-only">{{ __('ga.entertainment.section_relations') }}</caption>
                                <thead>
                                    <tr class="tw:text-left tw:text-on-surface-variant">
                                        <th scope="col" class="tw:px-2.5 tw:py-2">{{ __('ga.entertainment.relation_name') }}</th>
                                        <th scope="col" class="tw:px-2.5 tw:py-2">{{ __('ga.entertainment.position') }}</th>
                                        <th scope="col" class="tw:px-2.5 tw:py-2">{{ __('ga.entertainment.company') }}</th>
                                        <th scope="col" class="tw:px-2.5 tw:py-2">{{ __('ga.entertainment.business_type') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($detail->relations as $relation)
                                        <tr class="tw:border-t tw:border-outline-variant">
                                            <td class="tw:px-2.5 tw:py-1.5">{{ $relation->relation_name }}</td>
                                            <td class="tw:px-2.5 tw:py-1.5">{{ $relation->position }}</td>
                                            <td class="tw:px-2.5 tw:py-1.5">{{ $relation->company_name }}</td>
                                            <td class="tw:px-2.5 tw:py-1.5">{{ $relation->business_type }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endforeach

                <div class="tw:flex tw:items-center tw:justify-between tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3.5 tw:py-2.5 tw:text-ui-xs">
                    <span class="tw:font-bold tw:text-on-surface">{{ __('ga.entertainment.total_summary_label') }}</span>
                    <span class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-primary">{{ $money($eventsTotal) }}</span>
                </div>
            </div>
        @else
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.entertainment.not_recorded') }}</p>
        @endif
    </x-ui.card>
@endif

@endif

@if($extrasSection !== 'lines')
@if($claim->isAdvanceShortfall() && $claim->advanceClaim)
    <x-ui.alert tone="info">{{ __('ga.settlement.shortfall_description', ['number' => $claim->advanceClaim->claim_number]) }}</x-ui.alert>
@endif

@if($claim->isAdvanceRequest())
    <x-ui.card :title="__('ga.settlement.status_title')">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:text-ui-xs">
            <x-ui.status-chip :tone="\App\Support\StatusHelper::gaAdvanceStateTone($state)">{{ \App\Support\StatusHelper::gaAdvanceStateLabel($state) }}</x-ui.status-chip>
            <span class="tw:text-on-surface-variant">{{ __('ga.advance.category') }}: <strong class="tw:text-on-surface">{{ GaClaim::advanceCategoryLabel($claim->advance_category) }}</strong></span>
            {{-- Days since the DRP transfer date (GaClaim::disbursedOn), in business-calendar days. --}}
            @if($state === GaClaim::ADVANCE_STATE_OPEN && ($daysOpen = $claim->daysSinceDisbursement()) !== null)
                <span class="tw:text-on-surface-variant ui-tabular-nums">{{ __('ga.advance.days_open', ['days' => $daysOpen]) }}</span>
                @if($claim->isAdvanceSettlementOverdue())
                    <x-ui.status-chip tone="warning">{{ __('ga.advance.overdue_badge', ['days' => GaClaim::advanceSettlementAlertDays()]) }}</x-ui.status-chip>
                @endif
            @endif
        </div>

        @if($settlement)
            @if($settlement->isEditedByGa())
                <div class="tw:mt-3 tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3 tw:py-2 tw:text-ui-xs tw:text-on-surface">
                    <x-ui.status-chip tone="info">{{ __('ga.ga_approval.edit.edited_badge') }}</x-ui.status-chip>
                    <span class="tw:italic">
                        {{ __('ga.ga_approval.edit.edited_meta', [
                            'name' => $settlement->gaEditor?->name ?? 'GA',
                            'date' => $fmt->timestamp($settlement->ga_edited_at),
                        ]) }}
                    </span>
                </div>
            @endif
            <dl class="tw:m-0 tw:mt-4 tw:grid tw:grid-cols-2 tw:gap-3 tw:text-ui-xs">
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.outcome') }}</dt><dd class="tw:m-0 tw:font-semibold">{{ GaAdvanceSettlement::outcomeLabel($settlement->outcome) }}</dd></div>
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.status_title') }}</dt><dd class="tw:m-0"><x-ui.status-chip :tone="$settlement->statusEnum()->tone()">{{ $settlement->statusEnum()->label() }}</x-ui.status-chip></dd></div>
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.realization') }}</dt><dd class="tw:m-0 tw:font-semibold ui-tabular-nums">{{ $money($settlement->realization_amount) }}</dd></div>
                <div><dt class="tw:text-on-surface-variant">{{ GaAdvanceSettlement::outcomeLabel($settlement->outcome) }}</dt><dd class="tw:m-0 tw:font-semibold ui-tabular-nums">{{ $money($settlement->difference_amount) }}</dd></div>
                @if($settlement->refund_transfer_date)
                    <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.refund_transfer_date') }}</dt><dd class="tw:m-0">{{ $fmt->date($settlement->refund_transfer_date) }}</dd></div>
                @endif
                @if($settlement->shortfallClaim)
                    @php
                        $sfClaim = $settlement->shortfallClaim;
                        $sfVoucher = $sfClaim->paymentVoucher;
                    @endphp
                    <div class="tw:col-span-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3 tw:grid tw:gap-2">
                        <dt class="tw:text-on-surface-variant tw:font-semibold">{{ __('ga.settlement.shortfall_section') }}</dt>
                        <dd class="tw:m-0 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                @if(! empty($shortfallShowUrl))
                                    <a href="{{ $shortfallShowUrl }}" class="tw:font-bold tw:text-primary tw:underline ui-tabular-nums">
                                        {{ $sfClaim->claim_number }}
                                    </a>
                                @else
                                    <strong class="ui-tabular-nums tw:text-on-surface">{{ $sfClaim->claim_number }}</strong>
                                @endif
                                @if($sfVoucher)
                                    <span class="tw:text-on-surface-variant ui-tabular-nums">· {{ $sfVoucher->voucher_number }}</span>
                                    <x-ui.status-chip :tone="StatusHelper::localFinanceTone($sfVoucher->status)">
                                        {{ StatusHelper::localFinanceLabel($sfVoucher->status) }}
                                    </x-ui.status-chip>
                                @endif
                            </div>
                            @if($sfVoucher && ! empty($shortfallPrintUrl))
                                <x-payment.branch-header-picker
                                    mode="print-toolbar"
                                    :selected="$sfVoucher->resolvedCompanyBranch()"
                                    :print-url="$shortfallPrintUrl"
                                    :download-url="$shortfallPrintUrl"
                                    :print-label="__('ga.settlement.download_shortfall_voucher').' ('.$sfVoucher->voucher_number.')'"
                                    print-variant="outline-primary"
                                    id-prefix="shortfall-voucher-branch"
                                />
                            @endif
                        </dd>
                    </div>
                @endif
            </dl>
            @if($settlement->revision_reason)
                <div class="tw:mt-3"><x-ui.alert tone="warning">{{ $settlement->revision_reason }}</x-ui.alert></div>
            @endif
            @if($settlement->isPendingGa() && ! request()->routeIs('ga.approvals.*'))
                <div class="tw:mt-3">
                    <x-ui.alert tone="info" :title="__('ga.ga_approval.banners.settlement_pending_title')">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
                            <div>{{ __('ga.ga_approval.banners.settlement_waiting_body') }}</div>
                            @if(auth()->user()?->can('decideAsGa', $claim))
                                <x-ui.button :href="route('ga.approvals.show', $claim)" variant="primary" size="sm">
                                    <x-slot:leading><x-ui.icon name="clipboard-check" size="sm" /></x-slot:leading>
                                    {{ __('ga.ga_approval.actions.open_approval_page') }}
                                </x-ui.button>
                            @endif
                        </div>
                    </x-ui.alert>
                </div>
            @endif

            @if($settlement->documents->isNotEmpty())
                <h3 class="tw:m-0 tw:mt-4 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.settlement.documents') }}</h3>
                <ul class="tw:m-0 tw:mt-1 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                    @foreach($settlement->documents as $doc)
                        <li><a href="{{ route('ga-claim-documents.show', $doc) }}" class="tw:underline" data-pdf-preview>{{ $doc->original_filename }}</a>
                            <span class="tw:text-on-surface-variant">({{ $doc->document_type === 'refund_proof' ? __('ga.settlement.refund_proof') : __('ga.settlement.receipts') }}, rev {{ $doc->revision_number }})</span></li>
                    @endforeach
                </ul>
            @endif

            <h3 class="tw:m-0 tw:mt-4 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.settlement.history') }}</h3>
            <ol class="tw:m-0 tw:mt-1 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                @foreach($settlement->histories as $history)
                    <li>{{ __('ga.settlement.events.'.$history->event) }} · {{ $history->actor?->name }} · {{ $fmt->timestamp($history->created_at) }}@if($history->notes) · {{ $history->notes }}@endif</li>
                @endforeach
            </ol>
        @else
            <p class="tw:m-0 tw:mt-3 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.settlement.none') }}</p>
        @endif

        @if(! empty($settleUrl) && $state === 'open')
            <div class="tw:mt-4">
                <x-ui.button :href="$settleUrl" variant="primary" size="sm">
                    <x-slot:leading><x-ui.icon name="file-text" size="sm" /></x-slot:leading>
                    {{ __('ga.advance.settle_cta') }}
                </x-ui.button>
            </div>
        @endif

        @if(! empty($verifyUrl) && $settlement && in_array($settlement->status, ['SUBMITTED', 'AWAITING_PAYMENT'], true))
            <section class="tw:mt-4 tw:pt-4 tw:border-t tw:border-outline-variant tw:grid tw:gap-3" aria-labelledby="stl-verify-title">
                <h3 id="stl-verify-title" class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.settlement.verify_title') }}</h3>
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.settlement.verify_help') }}</p>
                @if($settlement->status === 'SUBMITTED')
                    <form method="POST" action="{{ $verifyUrl }}">
                        @csrf
                        <input type="hidden" name="decision" value="approve">
                        <x-ui.button type="submit" variant="primary" size="sm">{{ __('ga.settlement.approve') }}</x-ui.button>
                    </form>
                @endif
                <form method="POST" action="{{ $verifyUrl }}" class="tw:grid tw:gap-2">
                    @csrf
                    <input type="hidden" name="decision" value="revision">
                    <div>
                        <label for="stl-revision-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.settlement.revision_reason') }} <span class="tw:text-error" aria-hidden="true">*</span></label>
                        <textarea id="stl-revision-reason" name="reason" rows="2" maxlength="1000" required class="ui-textarea"
                            @error('reason', 'settlementVerify') aria-invalid="true" aria-describedby="stl-revision-reason-error" @enderror>{{ $errors->settlementVerify->any() ? old('reason') : '' }}</textarea>
                        @error('reason', 'settlementVerify')
                            <p id="stl-revision-reason-error" class="ui-field-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <x-ui.button type="submit" variant="danger-outline" size="sm">{{ __('ga.settlement.request_revision') }}</x-ui.button>
                </form>
            </section>
        @endif
    </x-ui.card>
@endif
@endif
