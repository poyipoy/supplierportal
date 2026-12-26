{{-- Port of Discharge and Incoterms: optional on a draft, required on submit (decisions 11-13). --}}
@if($inforLayout ?? false)
    <div class="ui-infor-form__columns">
        <div>
            <h2 class="ui-infor-form__group-title">{{ __('purchasing.infor.group_delivery') }}</h2>
            <div class="ui-infor-form__field-rows">
                <div class="ui-infor-form__field-row">
                    <label for="port_of_discharge" class="ui-infor-form__field-label">{{ __('procurement.logistics.port_of_discharge') }}</label>
                    <x-ui.select
                        name="port_of_discharge"
                        id="port_of_discharge"
                        size="sm"
                        :options="\App\Support\Procurement\LogisticsTerms::portOptions()"
                        :value="$pr?->port_of_discharge"
                        :placeholder="__('procurement.logistics.select_port')"
                    />
                </div>
                <div class="ui-infor-form__field-row">
                    <label for="incoterm" class="ui-infor-form__field-label">{{ __('procurement.logistics.incoterm') }}</label>
                    <x-ui.select
                        name="incoterm"
                        id="incoterm"
                        size="sm"
                        :options="\App\Support\Procurement\LogisticsTerms::incotermOptions()"
                        :value="$pr?->incoterm"
                        :placeholder="__('procurement.logistics.select_incoterm')"
                    />
                </div>
            </div>
            <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('procurement.logistics.required_on_submit_hint') }}</p>
        </div>

        <div>
            <h2 class="ui-infor-form__group-title">{{ __('procurement.deadline.label') }}</h2>
            <div class="ui-infor-form__field-rows">
                @include('purchasing.pr._quotation_deadline_fields', ['inforLayout' => true])
                @include('purchasing.pr._sealed_field', ['inforLayout' => true])
            </div>
        </div>
    </div>
@else
    <x-ui.select
        name="port_of_discharge"
        id="port_of_discharge"
        :label="__('procurement.logistics.port_of_discharge')"
        :options="\App\Support\Procurement\LogisticsTerms::portOptions()"
        :value="$pr?->port_of_discharge"
        :placeholder="__('procurement.logistics.select_port')"
        :helper="__('procurement.logistics.required_on_submit_hint')"
    />
    <x-ui.select
        name="incoterm"
        id="incoterm"
        :label="__('procurement.logistics.incoterm')"
        :options="\App\Support\Procurement\LogisticsTerms::incotermOptions()"
        :value="$pr?->incoterm"
        :placeholder="__('procurement.logistics.select_incoterm')"
        :helper="__('procurement.logistics.required_on_submit_hint')"
    />
    @include('purchasing.pr._quotation_deadline_fields')
    @include('purchasing.pr._sealed_field')
@endif
