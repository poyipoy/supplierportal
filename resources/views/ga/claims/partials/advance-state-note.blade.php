{{--
    Advance Payment state under a claim row in claim lists (advance requests only), so a disbursed
    advance no longer reads as finished from the claim status alone.
    @param GaClaim $claim  with advanceSettlement loaded and withDisbursedOn() selected (no extra queries)
    @param string  $align  'center' (table cell) or 'start' (mobile card)
--}}
@if($claim->isAdvanceRequest())
    @php
        $noteState = $claim->advanceState();
        $noteDays = $noteState === \App\Models\GaClaim::ADVANCE_STATE_OPEN ? $claim->daysSinceDisbursement() : null;
    @endphp
    <div class="tw:mt-1 tw:flex tw:flex-wrap tw:items-center tw:gap-1 tw:text-ui-xs tw:text-on-surface-variant {{ ($align ?? 'center') === 'start' ? 'tw:justify-start' : 'tw:justify-center' }}">
        <span>{{ \App\Support\StatusHelper::gaAdvanceStateLabel($noteState) }}@if($noteDays !== null) · {{ __('ga.advance.days_open', ['days' => $noteDays]) }}@endif</span>
        @if($claim->isAdvanceSettlementOverdue())
            <x-ui.status-chip tone="warning">{{ __('ga.advance.overdue_badge', ['days' => \App\Models\GaClaim::advanceSettlementAlertDays()]) }}</x-ui.status-chip>
        @endif
    </div>
@endif
