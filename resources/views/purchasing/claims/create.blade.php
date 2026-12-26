@extends('layouts.app')

@section('title', __('claims.copy.create_material_claim_adasi_portal'))
@section('page-title', __('claims.copy.submit_material_claim'))

@section('content')
@php
    $isFlush = \App\Support\Ui\Surface::flush();
@endphp
<div class="tw:grid tw:gap-4">
    <x-ui.page-header
        :title="__('claims.copy.submit_material_claim')"
        :eyebrow="__('claims.copy.quality_discrepancy_action')"
        :description="__('claims.page.submission_help', ['po' => $inspection->purchaseOrder->po_number])"
        :breadcrumbs="[
            __('purchasing.breadcrumbs.material_claims') => \App\Support\PurchasingNavigation::backUrl('purchasing.claims.index'),
            __('purchasing.breadcrumbs.submit_claim') => null,
        ]"
    >
        <x-slot:actions>
            <x-ui.button :href="\App\Support\PurchasingNavigation::backUrl('purchasing.claims.index')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('claims.copy.back_to_claim_list') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if($isFlush)
        <section class="tw:grid tw:gap-2 tw:border-y tw:border-outline-variant tw:py-3">
            <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('claims.comparison.title') }}</h2>
            @include('claims._ng-comparison', ['materials' => $materials])
        </section>
    @else
        <x-ui.card :title="__('claims.comparison.title')" padding="none">
            @include('claims._ng-comparison', ['materials' => $materials])
        </x-ui.card>
    @endif

    <form action="{{ route('purchasing.claims.store') }}" method="POST" id="claimForm">
        @csrf
        <input type="hidden" name="return_url" value="{{ is_string(request('return_url')) ? request('return_url') : '' }}">
        <input type="hidden" name="inspection_id" value="{{ $inspection->id }}">

        <div class="tw:grid tw:items-start tw:gap-4 tw:lg:grid-cols-[minmax(0,2fr)_minmax(19rem,1fr)]">
            {{-- Form Column --}}
            <div class="tw:grid tw:gap-4">
                <x-ui.form-section
                    :title="__('claims.copy.claim_particulars')"
                    :description="__('claims.copy.detail_the_material_defect_the_desired_compensatory_resolution_and_the_deadline_for_supplier_respons')"
                >
                    <div class="tw:grid tw:gap-4">
                        <x-ui.textarea
                            name="description"
                    :label="__('claims.copy.problem_description_and_discrepancy')"
                            :value="$draft"
                            :helper="$draft === '' ? null : __('claims.comparison.draft_help')"
                            :rows="12"
                            required
                            :placeholder="__('claims.copy.e_g_thickness_deviation_actual_34_2mm_vs_spec_35_0mm_surface_crack_on_2_pcs')"
                        />
                        <x-ui.textarea
                            name="resolution_expected"
                            :label="__('claims.copy.expected_resolution_remedy')"
                            :rows="3"
                            required
                            :placeholder="__('claims.copy.e_g_full_lot_replacement_within_14_days_or_credit_note_on_next_invoice')"
                        />
                        <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                            <x-ui.date-picker
                                name="deadline"
                                :label="__('claims.copy.supplier_response_deadline')"
                                :min="$minDeadline"
                                :helper="__('claims.copy.provide_reasonable_business_days_for_supplier_investigation_and_response')"
                                required
                            />
                        </div>
                    </div>
                </x-ui.form-section>

                <x-ui.action-bar class="tw:mt-2">
                    <x-slot:left>
                        <x-ui.button :href="\App\Support\PurchasingNavigation::backUrl('purchasing.claims.index')" variant="ghost" size="sm">
                            <x-ui.icon name="arrow-left" size="sm" />
                            <span>{{ __('claims.copy.cancel') }}</span>
                        </x-ui.button>
                    </x-slot:left>
                    <x-slot:right>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-ui.icon name="send" size="sm" />
                            <span>{{ __('claims.copy.send_claim_to_supplier') }}</span>
                        </x-ui.button>
                    </x-slot:right>
                </x-ui.action-bar>
            </div>

            {{-- QC Reference Column --}}
            <aside class="tw:grid tw:gap-4">
                @if($isFlush)
                    <section class="tw:grid tw:gap-3 tw:border-t tw:border-outline-variant tw:pt-3 tw:lg:border-t-0 tw:lg:border-s tw:lg:ps-4 tw:lg:pt-0">
                        <div class="tw:flex tw:items-center tw:justify-between tw:gap-2">
                            <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('claims.copy.qc_inspection_reference') }}</h2>
                            <x-ui.icon-button :href="\App\Support\PurchasingNavigation::toRoute('qc.inspections.show', $inspection)" icon="external-link" :label="__('claims.copy.view_full_qc_inspection_report')" variant="outline" size="sm" />
                        </div>

                        <x-ui.record-fields>
                            <x-ui.record-field :label="__('claims.copy.po_number')" :value="$inspection->purchaseOrder->po_number" :numeric="true" />
                            <x-ui.record-field :label="__('claims.copy.supplier')" :value="$inspection->purchaseOrder->supplier->name" />
                            <x-ui.record-field :label="__('claims.copy.inspection_date')" :value="$inspection->inspected_at ? app(\App\Services\RegionalDisplayFormatter::class)->zonedTimestamp($inspection->inspected_at, 'datetime_comma') : '-'" :numeric="true" />
                        </x-ui.record-fields>

                        @if($inspection->attachments->count() > 0)
                            <div>
                                <div class="tw:font-bold tw:text-on-surface-variant tw:text-ui-xs tw:uppercase tw:mb-1">{{ __('claims.copy.qc_evidence_photos') }}</div>
                                <div class="tw:grid tw:grid-cols-3 tw:gap-2">
                                    @foreach($inspection->attachments as $att)
                                        <div>
                                            <a href="{{ route('attachments.show', $att) }}" class="tw:block tw:border tw:border-outline-variant tw:rounded-ui-sm tw:overflow-hidden tw:h-20 tw:bg-surface-low image-preview-trigger" title="{{ $att->file_name }}">
                                                <img src="{{ route('attachments.show', $att) }}" alt="{{ __('claims.copy.qc_evidence_thumbnail_alt', ['file' => $att->file_name]) }}" width="107" height="80" loading="lazy" decoding="async" class="tw:w-full tw:h-full tw:object-cover">
                                            </a>
                                        </div>
                                    @endforeach
                                </div>
                                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-1.5">{{ __('claims.copy.click_photo_to_view_with_interactive_zoom_photos_are_automatically_attached_to_supplier_claim_notice') }}</div>
                            </div>
                        @endif
                    </section>
                @else
                    <x-ui.card :title="__('claims.copy.qc_inspection_reference')">
                        <x-slot:actions>
                            <x-ui.icon-button :href="\App\Support\PurchasingNavigation::toRoute('qc.inspections.show', $inspection)" icon="external-link" :label="__('claims.copy.view_full_qc_inspection_report')" variant="outline" size="sm" />
                        </x-slot:actions>

                        <x-ui.record-fields class="tw:mb-3">
                            <x-ui.record-field :label="__('claims.copy.po_number')" :value="$inspection->purchaseOrder->po_number" :numeric="true" />
                            <x-ui.record-field :label="__('claims.copy.supplier')" :value="$inspection->purchaseOrder->supplier->name" />
                            <x-ui.record-field :label="__('claims.copy.inspection_date')" :value="$inspection->inspected_at ? app(\App\Services\RegionalDisplayFormatter::class)->zonedTimestamp($inspection->inspected_at, 'datetime_comma') : '-'" :numeric="true" />
                        </x-ui.record-fields>

                        @if($inspection->attachments->count() > 0)
                            <div>
                                <div class="tw:font-bold tw:text-on-surface-variant tw:text-ui-xs tw:uppercase tw:mb-1">{{ __('claims.copy.qc_evidence_photos') }}</div>
                                <div class="tw:grid tw:grid-cols-3 tw:gap-2">
                                    @foreach($inspection->attachments as $att)
                                        <div>
                                            <a href="{{ route('attachments.show', $att) }}" class="tw:block tw:border tw:border-outline-variant tw:rounded-ui-sm tw:overflow-hidden tw:h-20 tw:bg-surface-low image-preview-trigger" title="{{ $att->file_name }}">
                                                <img src="{{ route('attachments.show', $att) }}" alt="{{ __('claims.copy.qc_evidence_thumbnail_alt', ['file' => $att->file_name]) }}" width="107" height="80" loading="lazy" decoding="async" class="tw:w-full tw:h-full tw:object-cover">
                                            </a>
                                        </div>
                                    @endforeach
                                </div>
                                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-1.5">{{ __('claims.copy.click_photo_to_view_with_interactive_zoom_photos_are_automatically_attached_to_supplier_claim_notice') }}</div>
                            </div>
                        @endif
                    </x-ui.card>
                @endif
            </aside>
        </div>
    </form>
</div>
@endsection
