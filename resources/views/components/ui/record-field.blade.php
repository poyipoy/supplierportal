@props([
    'label',
    'value' => null,
    'numeric' => false,
    'wide' => false,
])

{{--
    One "Label: value" row inside <x-ui.record-fields>. Pass `value` for plain text or use the slot
    for chips, links, and formatted amounts. An empty value renders an accessible em dash.
    Wide values keep the user's own line breaks (white-space: pre-line), so the <dd> stays on one line here.
--}}
@php
    $isFlush = \App\Support\Ui\Surface::flush();
    // The flush row draws the colon in CSS; drop a trailing one that legacy copy keys still carry.
    $labelText = preg_replace('/\s*[:\x{FF1A}]\s*$/u', '', (string) $label);
    $slotHtml = trim((string) $slot);
    $hasValue = $slotHtml !== '' || (is_string($value) ? trim($value) !== '' : $value !== null);
@endphp

<div {{ $attributes->class([
    'ui-record-field' => $isFlush,
    'ui-record-field--wide' => $isFlush && $wide,
    'tw:grid tw:grid-cols-1 tw:gap-0.5 tw:sm:grid-cols-[minmax(8rem,11rem)_minmax(0,1fr)] tw:sm:gap-3' => ! $isFlush,
]) }}>
    <dt @class([
        'ui-record-field__label' => $isFlush,
        'tw:text-ui-sm tw:text-on-surface-variant' => ! $isFlush,
    ])>{{ $labelText }}</dt>
    <dd @class([
        'ui-record-field__value' => $isFlush,
        'tw:m-0 tw:min-w-0 tw:text-ui-sm tw:text-on-surface tw:[overflow-wrap:anywhere]' => ! $isFlush,
        'ui-tabular-nums' => $numeric,
    ])>@if($slotHtml !== ''){{ new \Illuminate\Support\HtmlString($slotHtml) }}@elseif($hasValue){{ $value }}@else<span aria-hidden="true">—</span><span class="tw:sr-only">{{ __('common.record_workspace.empty_value') }}</span>@endif</dd>
</div>
