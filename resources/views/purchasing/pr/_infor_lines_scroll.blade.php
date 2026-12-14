{{-- Infor LN 6-button vertical scrollbar for the Requisition Lines table (#prTableContainer).
     Same visuals as the AG Grid records rail; resources/js/pr-infor-form.js drives native scrolling. --}}
@php
    $prScrollButtons = [
        'first' => ['arrow-up-to-line', __('table.records.first_record')],
        'prev-page' => ['chevrons-up', __('table.records.previous_records')],
        'up' => ['chevron-up', __('table.records.previous_record')],
    ];
    $prScrollButtonsEnd = [
        'down' => ['chevron-down', __('table.records.next_record')],
        'next-page' => ['chevrons-down', __('table.records.next_records')],
        'last' => ['arrow-down-to-line', __('table.records.last_record')],
    ];
@endphp
<div class="ui-ag-records-scroll ui-infor-form__lines-scroll" data-pr-lines-scroll hidden>
    @foreach($prScrollButtons as $kind => [$icon, $label])
        <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--{{ $kind }}" data-pr-scroll="{{ $kind }}" aria-controls="prTableContainer" aria-label="{{ $label }}" aria-disabled="true" data-ui-tooltip="{{ $label }}" data-ui-tooltip-placement="left">
            <x-ui.icon :name="$icon" aria-hidden="true" />
        </button>
    @endforeach
    <div class="ui-ag-records-scroll__track" data-pr-scroll-track role="scrollbar" aria-orientation="vertical" aria-controls="prTableContainer" aria-label="{{ __('table.records.position_label') }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
        <div class="ui-ag-records-scroll__thumb" data-pr-scroll-thumb></div>
    </div>
    @foreach($prScrollButtonsEnd as $kind => [$icon, $label])
        <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--{{ $kind }}" data-pr-scroll="{{ $kind }}" aria-controls="prTableContainer" aria-label="{{ $label }}" aria-disabled="true" data-ui-tooltip="{{ $label }}" data-ui-tooltip-placement="left">
            <x-ui.icon :name="$icon" aria-hidden="true" />
        </button>
    @endforeach
</div>
