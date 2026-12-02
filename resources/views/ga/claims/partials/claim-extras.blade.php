{{--
    Nominative data, shortfall link and Advance Payment settlement panel for a claim detail page.
    @param GaClaim     $claim
    @param string|null $settleUrl  settlement form (when the viewer may settle)
    @param string|null $verifyUrl  Finance verification endpoint
--}}
@php
    $claim->loadMissing(['entertainmentDetail.relations', 'advanceSettlement.documents', 'advanceSettlement.histories.actor', 'advanceSettlement.shortfallClaim.paymentVoucher', 'advanceClaim']);
    $detail = $claim->entertainmentDetail;
    $settlement = $claim->advanceSettlement;
    $state = $claim->advanceState();
    $fmt = $regionalFormatter;
    $money = fn ($v) => $v === null ? '-' : 'Rp '.$fmt->money((string) $v, 2);
@endphp

@if($claim->isEntertainmentSales() || $detail)
    <x-ui.card :title="__('ga.entertainment.detail_title')">
        @if($detail)
            <dl class="tw:m-0 tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-3 tw:text-ui-xs">
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.given_on') }}</dt><dd class="tw:m-0 tw:font-semibold">{{ $fmt->date($detail->given_on) }}</dd></div>
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.type') }}</dt><dd class="tw:m-0 tw:font-semibold">{{ $detail->typeDisplay() }}</dd></div>
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.venue_name') }}</dt><dd class="tw:m-0 tw:font-semibold">{{ $detail->venue_name }}</dd></div>
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.value') }}</dt><dd class="tw:m-0 tw:font-semibold ui-tabular-nums">{{ $money($claim->isAdvanceRequest() ? $settlement?->realization_amount : $claim->amount) }}</dd></div>
                <div class="tw:sm:col-span-2"><dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.venue_address') }}</dt><dd class="tw:m-0">{{ $detail->venue_address }}</dd></div>
                <div class="tw:sm:col-span-2"><dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.business_purpose') }}</dt><dd class="tw:m-0">{{ $detail->business_purpose }}</dd></div>
                @if($detail->internal_participants)
                    <div class="tw:sm:col-span-2"><dt class="tw:text-on-surface-variant">{{ __('ga.entertainment.internal_participants') }}</dt><dd class="tw:m-0">{{ $detail->internal_participants }}</dd></div>
                @endif
            </dl>
            <div class="tw:mt-4 tw:overflow-x-auto tw:rounded-ui-sm tw:border tw:border-outline-variant">
                <table class="tw:w-full tw:text-ui-xs">
                    <caption class="tw:sr-only">{{ __('ga.entertainment.section_relations') }}</caption>
                    <thead><tr class="tw:text-left tw:text-on-surface-variant">
                        <th scope="col" class="tw:px-2 tw:py-2">{{ __('ga.entertainment.relation_name') }}</th>
                        <th scope="col" class="tw:px-2 tw:py-2">{{ __('ga.entertainment.position') }}</th>
                        <th scope="col" class="tw:px-2 tw:py-2">{{ __('ga.entertainment.company') }}</th>
                        <th scope="col" class="tw:px-2 tw:py-2">{{ __('ga.entertainment.business_type') }}</th>
                    </tr></thead>
                    <tbody>
                        @foreach($detail->relations as $relation)
                            <tr class="tw:border-t tw:border-outline-variant">
                                <td class="tw:px-2 tw:py-1.5">{{ $relation->relation_name }}</td>
                                <td class="tw:px-2 tw:py-1.5">{{ $relation->position }}</td>
                                <td class="tw:px-2 tw:py-1.5">{{ $relation->company_name }}</td>
                                <td class="tw:px-2 tw:py-1.5">{{ $relation->business_type }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.entertainment.not_recorded') }}</p>
        @endif
    </x-ui.card>
@endif

@if($claim->isAdvanceShortfall() && $claim->advanceClaim)
    <x-ui.alert tone="info">{{ __('ga.settlement.shortfall_description', ['number' => $claim->advanceClaim->claim_number]) }}</x-ui.alert>
@endif

@if($claim->isAdvanceRequest())
    <x-ui.card :title="__('ga.settlement.status_title')">
        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:text-ui-xs">
            <x-ui.status-chip :tone="match ($state) { 'settled' => 'success', 'open', 'awaiting_dept_head' => 'warning', 'cancelled' => 'error', default => 'info' }">{{ __('ga.advance.state.'.$state) }}</x-ui.status-chip>
            <span class="tw:text-on-surface-variant">{{ __('ga.advance.category') }}: <strong class="tw:text-on-surface">{{ \App\Models\GaClaim::advanceCategoryLabel($claim->advance_category) }}</strong></span>
            @if($state === 'open' && $claim->paid_at)
                <span class="tw:text-on-surface-variant ui-tabular-nums">{{ __('ga.advance.days_open', ['days' => (int) $claim->paid_at->diffInDays(now())]) }}</span>
            @endif
        </div>

        @if($settlement)
            <dl class="tw:m-0 tw:mt-4 tw:grid tw:grid-cols-2 tw:gap-3 tw:text-ui-xs">
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.outcome') }}</dt><dd class="tw:m-0 tw:font-semibold">{{ \App\Models\GaAdvanceSettlement::outcomeLabel($settlement->outcome) }}</dd></div>
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.status_title') }}</dt><dd class="tw:m-0"><x-ui.status-chip :tone="$settlement->statusEnum()->tone()">{{ $settlement->statusEnum()->label() }}</x-ui.status-chip></dd></div>
                <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.realization') }}</dt><dd class="tw:m-0 tw:font-semibold ui-tabular-nums">{{ $money($settlement->realization_amount) }}</dd></div>
                <div><dt class="tw:text-on-surface-variant">{{ \App\Models\GaAdvanceSettlement::outcomeLabel($settlement->outcome) }}</dt><dd class="tw:m-0 tw:font-semibold ui-tabular-nums">{{ $money($settlement->difference_amount) }}</dd></div>
                @if($settlement->refund_transfer_date)
                    <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.refund_transfer_date') }}</dt><dd class="tw:m-0">{{ $fmt->date($settlement->refund_transfer_date) }}</dd></div>
                @endif
                @if($settlement->shortfallClaim)
                    <div><dt class="tw:text-on-surface-variant">{{ __('ga.settlement.shortfall_section') }}</dt><dd class="tw:m-0">{{ $settlement->shortfallClaim->claim_number }} · {{ $settlement->shortfallClaim->paymentVoucher?->voucher_number ?? '-' }}</dd></div>
                @endif
            </dl>
            @if($settlement->revision_reason)
                <div class="tw:mt-3"><x-ui.alert tone="warning">{{ $settlement->revision_reason }}</x-ui.alert></div>
            @endif

            @if($settlement->documents->isNotEmpty())
                <h3 class="tw:m-0 tw:mt-4 tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ __('ga.settlement.documents') }}</h3>
                <ul class="tw:m-0 tw:mt-1 tw:ps-4 tw:grid tw:gap-1 tw:text-ui-xs">
                    @foreach($settlement->documents as $doc)
                        <li><a href="{{ route('ga-claim-documents.show', $doc) }}" class="tw:underline" target="_blank" rel="noopener">{{ $doc->original_filename }}</a>
                            <span class="tw:text-on-surface-variant">({{ $doc->document_type === 'refund_proof' ? __('ga.settlement.refund_proof') : __('ga.settlement.receipts') }}, rev {{ $doc->revision_number }})</span></li>
                    @endforeach
                </ul>
            @endif

            <h3 class="tw:m-0 tw:mt-4 tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ __('ga.settlement.history') }}</h3>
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
                    <label for="stl-revision-reason" class="ui-label tw:text-ui-xs tw:font-semibold">{{ __('ga.settlement.revision_reason') }} <span class="tw:text-error" aria-hidden="true">*</span></label>
                    <textarea id="stl-revision-reason" name="reason" rows="2" maxlength="1000" required class="ui-textarea tw:text-ui-xs"
                        @error('reason', 'settlementVerify') aria-invalid="true" aria-describedby="stl-revision-reason-error" @enderror>{{ $errors->settlementVerify->any() ? old('reason') : '' }}</textarea>
                    @error('reason', 'settlementVerify')
                        <p id="stl-revision-reason-error" class="ui-field-error" role="alert">{{ $message }}</p>
                    @enderror
                    <x-ui.button type="submit" variant="danger-outline" size="sm">{{ __('ga.settlement.request_revision') }}</x-ui.button>
                </form>
            </section>
        @endif
    </x-ui.card>
@endif
