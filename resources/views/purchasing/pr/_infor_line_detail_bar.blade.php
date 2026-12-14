{{-- Infor LN "Purchase Requisition Lines" detail header (tdpur2502m000 pattern). Opened from a line's
     arrow; resources/js/pr-infor-form.js lays the same row out as a form, so edits stay in the real inputs. --}}
<div class="ui-infor-form__line-detail-bar" data-pr-line-detail-bar hidden>
    <div class="ui-infor-form__line-detail-head">
        <button type="button" class="ui-infor-form__cmd-btn ui-focus-ring" data-pr-line-detail-close aria-label="{{ __('purchasing.infor.line_details_back') }}" data-ui-tooltip="{{ __('purchasing.infor.line_details_back') }}">
            <x-ui.icon name="arrow-left" size="sm" aria-hidden="true" />
            <span>{{ __('purchasing.infor.tab_lines') }}</span>
        </button>
        <span class="ui-infor-form__field-label" id="prLineDetailPositionLabel">{{ __('purchasing.infor.line_details_position') }}</span>
        <span class="ui-infor-form__readonly-box ui-infor-form__control--xs ui-tabular-nums" data-pr-line-detail-position aria-labelledby="prLineDetailPositionLabel"></span>
    </div>
    <div class="ui-infor-form__tabs ui-infor-form__line-detail-tabs" role="tablist" aria-label="{{ __('purchasing.infor.line_details_tabs_label') }}">
        @foreach(['item' => 'line_details_tab_item', 'quantity' => 'line_details_tab_quantity', 'remark' => 'line_details_tab_remark'] as $detailTab => $detailTabKey)
            <button type="button" role="tab" class="ui-infor-form__tab {{ $loop->first ? 'is-active' : '' }}" data-pr-line-detail-tab="{{ $detailTab }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" aria-controls="prTableContainer" tabindex="{{ $loop->first ? '0' : '-1' }}">
                {{ __('purchasing.infor.'.$detailTabKey) }}
            </button>
        @endforeach
    </div>
</div>
