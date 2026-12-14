{{--
    Infor LN Zoom button for an existing control (no input of its own).

    The lookup modal seeds from and writes back to `for` (a `<select>` or `<input>` selector), so the
    page keeps its native control, ids and scripts; see resources/js/lookup-proxy.js.

    Props:
    - entity:       LookupRegistry entity.
    - for:          CSS selector of the control that receives the pick.
    - labelFor:     optional selector of a text input that receives the row label (input targets).
    - paramsFrom:   optional ['param' => '#selector'] read when the zoom opens (e.g. the supplier).
    - multiple:     multi-row pick (use with a `<select multiple>`).
    - submit:       submit the target's form after a pick.
--}}
@props([
    'entity',
    'for',
    'labelFor' => null,
    'paramsFrom' => [],
    'multiple' => false,
    'submit' => false,
    'context' => 'all',
    'valueKey' => 'hash',
    'title' => null,
    'disabled' => false,
])

@php
    $lookupUrl = \App\Support\PortalPath::routePath('ui.lookups.index', ['entity' => $entity]);
    $browseLabel = __('table.lookup.browse_action', ['entity' => $title ?? __('table.lookup.titles.'.$entity)]);
@endphp

<span
    {{ $attributes->class(['ui-browse-proxy', 'is-disabled' => $disabled]) }}
    data-ui-browse-field
    data-lookup-entity="{{ $entity }}"
    data-lookup-url="{{ $lookupUrl }}"
    data-lookup-mode="{{ $multiple ? 'multi' : 'select' }}"
    data-lookup-context="{{ $context }}"
    data-lookup-value-key="{{ $valueKey }}"
    data-lookup-proxy-for="{{ $for }}"
    @if($labelFor) data-lookup-proxy-label="{{ $labelFor }}" @endif
    @if($paramsFrom !== []) data-lookup-params-from='@json($paramsFrom)' @endif
    @if($submit) data-lookup-proxy-submit @endif
    @if($title) data-lookup-title="{{ $title }}" @endif
>
    <button
        type="button"
        class="ui-browse-proxy__btn ui-focus-ring"
        data-ui-browse-trigger
        aria-label="{{ $browseLabel }}"
        data-ui-tooltip="{{ $browseLabel }}"
        @if($disabled) disabled @endif
    >
        <x-ui.icon name="text-search" size="sm" aria-hidden="true" />
    </button>
</span>

@pushOnce('scripts', 'adasi-lookup-modal')
    <x-ui.lookup-modal />
@endPushOnce
