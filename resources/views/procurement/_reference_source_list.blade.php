@props([
    'mainSources' => [],
    'altSources' => [],
    'fmt' => null,
    'fmtPrice' => null,
    'currencyLabel' => null,
    // Stable per-row key (item/snapshot id) so the dialog id is unique and deterministic on the page.
    'dialogKey' => null,
    'material' => null,
    // \ArrayObject collecting the rendered dialogs so the host emits them after its table (see below).
    'dialogSink' => null,
])

{{--
    "View PO Sources (n)" trigger for a reference price. The PO lines open in an Infor LN zoom dialog
    (procurement._reference_source_dialog) instead of expanding the table row.

    A <dialog> must not live inside a <td>: table rules would cascade into it. Hosts therefore pass
    `dialogSink` (new \ArrayObject) and print `{!! implode('', $sink->getArrayCopy()) !!}` after their
    table. Without a sink the dialog is rendered right after the trigger.
--}}
@php
    $mainList = is_array($mainSources) ? $mainSources : [];
    $altList = is_array($altSources) ? $altSources : [];
    $totalCount = count($mainList) + count($altList);
    $dialogId = 'refSources-'.($dialogKey ?? \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8)));
@endphp

@if($totalCount > 0)
    <div class="tw:mt-1 tw:text-start" data-reference-sources>
        <x-ui.button
            type="button"
            variant="outline-primary"
            size="sm"
            data-ui-modal-open="#{{ $dialogId }}"
            aria-haspopup="dialog"
        >{{ __('materials.reference_prices.historical.view_sources_count', ['count' => $totalCount]) }}</x-ui.button>
    </div>

    @php
        $dialogHtml = view('procurement._reference_source_dialog', [
            'dialogId' => $dialogId,
            'material' => $material,
            'mainSources' => $mainList,
            'altSources' => $altList,
            'fmt' => $fmt,
            'fmtPrice' => $fmtPrice,
            'currencyLabel' => $currencyLabel,
        ])->render();
    @endphp
    @if($dialogSink instanceof \ArrayObject)
        @php($dialogSink[] = $dialogHtml)
    @else
        {!! $dialogHtml !!}
    @endif
@endif
