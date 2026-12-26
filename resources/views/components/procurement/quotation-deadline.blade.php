{{--
    Quotation deadline of a requisition: the absolute time in the reader's regional
    zone, then the time left in words. Readable without JavaScript; the browser module
    (resources/js/quotation-deadline.js) only keeps the time left current.
--}}
@props([
    'pr',
    'lockSelector' => null,
    'reasonId' => null,
    'reasonText' => null,
])

@php
    $deadline = $pr->quotation_deadline_at;
    // A countdown on a cancelled or finished requisition would promise something that is gone.
    $live = in_array($pr->status, ['draft', 'submitted', 'bidding'], true);
    $iso = \App\Support\Procurement\QuotationDeadline::iso($deadline);
    $label = $deadline ? app(\App\Services\RegionalDisplayFormatter::class)->zonedTimestamp($deadline) : null;
@endphp

@if($deadline === null)
    <span {{ $attributes }}>{{ __('procurement.deadline.none') }}</span>
@elseif(! $live)
    <time {{ $attributes->class('ui-tabular-nums') }} datetime="{{ $iso }}">{{ $label }}</time>
@else
    <span
        {{ $attributes->class('tw:inline-flex tw:flex-wrap tw:items-baseline tw:gap-x-2') }}
        data-quotation-deadline
        data-deadline-at="{{ $iso }}"
        data-server-now="{{ \App\Support\Procurement\QuotationDeadline::iso(now()) }}"
        data-copy="{{ json_encode(\App\Support\Procurement\QuotationDeadline::copy()) }}"
        @if($lockSelector)
            data-deadline-lock="{{ $lockSelector }}"
            data-deadline-reason="#{{ $reasonId }}"
            data-deadline-reason-text="{{ $reasonText }}"
        @endif
    >
        <time class="ui-tabular-nums" datetime="{{ $iso }}">{{ $label }}</time>
        <span class="tw:font-semibold" data-deadline-remaining>{{ \App\Support\Procurement\QuotationDeadline::remainingLabel($deadline) }}</span>
    </span>
@endif
