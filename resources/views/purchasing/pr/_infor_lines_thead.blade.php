@php
    $isFlushLines = \App\Support\Ui\Surface::flush();
@endphp
<colgroup>
    @if($isFlushLines)
        <col style="width: 36px; min-width: 36px;">
        <col style="width: 32px; min-width: 32px;">
    @endif
    <col style="width: 48px; min-width: 48px;">
    <col style="width: 250px; min-width: 250px;">
    <col style="width: 165px; min-width: 165px;">
    <col style="width: 210px; min-width: 210px;">
    <col style="width: 110px; min-width: 110px;">
    <col style="width: 82px; min-width: 82px;">
    <col style="width: 102px; min-width: 102px;">
    <col style="width: 100px; min-width: 100px;">
    <col style="width: 100px; min-width: 100px;">
    <col style="width: 100px; min-width: 100px;">
    <col style="width: 100px; min-width: 100px;">
    <col style="width: 100px; min-width: 100px;">
    <col style="width: 160px; min-width: 160px;">
    <col style="width: 130px; min-width: 130px;">
    <col style="width: 180px; min-width: 180px;">
    @if(! $isFlushLines)
        <col style="width: 88px; min-width: 88px;">
    @endif
</colgroup>
<thead class="tw:text-center">
    <tr class="pr-group-header">
        @if($isFlushLines)
            <th scope="col" class="pr-sticky-select" data-matrix-sticky="start" data-matrix-col="select">
                <input
                    type="checkbox"
                    class="ui-check"
                    data-pr-select-all
                    aria-label="{{ __('purchasing.copy.select_all') }}"
                >
            </th>
            <th scope="col" class="pr-sticky-drill" data-matrix-sticky="start" data-matrix-col="drill"><span class="tw:sr-only">{{ __('purchasing.infor.line_details_column') }}</span></th>
        @endif
        <th scope="col" class="pr-sticky-number" @unless($isFlushLines) data-matrix-sticky="start" @endunless data-matrix-col="number">{{ __('purchasing.infor.line_column') }}</th>
        <th scope="col" class="pr-sticky-material" @unless($isFlushLines) data-matrix-sticky="start" @endunless data-matrix-col="material" data-pr-detail-tab="item"><span class="pr-required-mark tw:text-error" aria-hidden="true">*</span>{{ __('purchasing.copy.material') }}</th>
        <th scope="col" data-pr-detail-tab="item">HS Code</th>
        <th scope="col" data-pr-detail-tab="item">{{ __('purchasing.copy.grade') }}</th>
        <th scope="col" data-pr-detail-tab="item">{{ __('purchasing.copy.shape') }}</th>
        <th scope="colgroup" colspan="2" data-pr-detail-tab="quantity"><span class="pr-required-mark tw:text-error" aria-hidden="true">*</span>{{ __('purchasing.copy.order_quantity') }}</th>
        @foreach(\App\Models\PrItem::FIXED_DIMENSION_ORDER as $dimensionField)
            <th scope="col" data-pr-detail-tab="quantity">{{ \App\Models\PrItem::dimensionLabel($dimensionField) }} (mm)</th>
        @endforeach
        <th scope="col" data-pr-detail-tab="quantity">{{ __('purchasing.copy.weight_unit_kg_e8ab70') }}</th>
        <th scope="col" data-pr-detail-tab="quantity">{{ __('procurement.totals.total_kg') }}</th>
        <th scope="col" data-pr-detail-tab="remark">{{ __('purchasing.copy.remark') }}</th>
        @if(! $isFlushLines)
            <th scope="col" class="pr-sticky-action" data-matrix-sticky="end" data-matrix-col="action">{{ __('purchasing.copy.action') }}</th>
        @endif
    </tr>
    @if($isFlushLines)
        <tr class="ui-infor-form__lines-filter-row" data-pr-line-filter-row>
            <th class="pr-sticky-select" data-matrix-sticky="start" data-matrix-col="select" aria-hidden="true"></th>
            <th class="pr-sticky-drill" data-matrix-sticky="start" data-matrix-col="drill" aria-hidden="true"></th>
            <th class="pr-sticky-number" data-matrix-col="number">
                <span class="ui-infor-form__lines-filter-cell"><span class="ui-infor-form__lines-filter-op" aria-hidden="true">=</span><input type="text" class="ui-infor-form__lines-filter-input" data-pr-col-filter="line" aria-label="{{ __('table.qbe.filter_column', ['column' => __('purchasing.infor.line_column')]) }}"></span>
            </th>
            <th class="pr-sticky-material" data-matrix-col="material">
                <span class="ui-infor-form__lines-filter-cell"><span class="ui-infor-form__lines-filter-op" aria-hidden="true">[A]</span><input type="text" class="ui-infor-form__lines-filter-input" data-pr-col-filter="material" placeholder="{{ __('table.qbe.text_placeholder') }}" aria-label="{{ __('table.qbe.filter_column', ['column' => __('purchasing.copy.material')]) }}"></span>
            </th>
            <th>
                <span class="ui-infor-form__lines-filter-cell"><span class="ui-infor-form__lines-filter-op" aria-hidden="true">[A]</span><input type="text" class="ui-infor-form__lines-filter-input" data-pr-col-filter="hs_code" placeholder="{{ __('table.qbe.text_placeholder') }}" aria-label="{{ __('table.qbe.filter_column', ['column' => 'HS Code']) }}"></span>
            </th>
            <th>
                <span class="ui-infor-form__lines-filter-cell"><span class="ui-infor-form__lines-filter-op" aria-hidden="true">[A]</span><input type="text" class="ui-infor-form__lines-filter-input" data-pr-col-filter="grade" placeholder="{{ __('table.qbe.text_placeholder') }}" aria-label="{{ __('table.qbe.filter_column', ['column' => __('purchasing.copy.grade')]) }}"></span>
            </th>
            <th>
                <span class="ui-infor-form__lines-filter-cell"><span class="ui-infor-form__lines-filter-op" aria-hidden="true">[A]</span><select class="ui-infor-form__lines-filter-input" data-pr-col-filter="shape" aria-label="{{ __('table.qbe.filter_column', ['column' => __('purchasing.copy.shape')]) }}">
                    <option value="">{{ __('table.qbe.all_option') }}</option>
                    @foreach(\App\Models\PrItem::SHAPES as $shapeOpt)
                        <option value="{{ $shapeOpt }}">{{ $shapeOpt }}</option>
                    @endforeach
                </select></span>
            </th>
            <th>
                <span class="ui-infor-form__lines-filter-cell"><span class="ui-infor-form__lines-filter-op" aria-hidden="true">=</span><input type="text" class="ui-infor-form__lines-filter-input" data-pr-col-filter="quantity" aria-label="{{ __('table.qbe.filter_column', ['column' => __('purchasing.copy.order_quantity')]) }}"></span>
            </th>
            <th>
                <span class="ui-infor-form__lines-filter-cell"><span class="ui-infor-form__lines-filter-op" aria-hidden="true">[A]</span><input type="text" class="ui-infor-form__lines-filter-input" data-pr-col-filter="unit" placeholder="{{ __('table.qbe.text_placeholder') }}" aria-label="{{ __('table.qbe.filter_column', ['column' => __('purchasing.copy.unit')]) }}"></span>
            </th>
            @foreach(\App\Models\PrItem::FIXED_DIMENSION_ORDER as $dimEmpty)
                <th aria-hidden="true"></th>
            @endforeach
            <th aria-hidden="true"></th>
            <th aria-hidden="true"></th>
            <th>
                <span class="ui-infor-form__lines-filter-cell"><span class="ui-infor-form__lines-filter-op" aria-hidden="true">[A]</span><input type="text" class="ui-infor-form__lines-filter-input" data-pr-col-filter="remark" placeholder="{{ __('table.qbe.text_placeholder') }}" aria-label="{{ __('table.qbe.filter_column', ['column' => __('purchasing.copy.remark')]) }}"></span>
            </th>
        </tr>
    @endif
</thead>
