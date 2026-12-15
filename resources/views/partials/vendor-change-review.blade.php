{{--
    Pending vendor change requests on the vendor detail page (Finance Vendor Master, Purchasing
    Local Vendors). $reviews comes from App\Support\VendorChangeReview::pendingFor(); $idPrefix keeps
    ids unique per page. Approve/Reject open the dialogs in partials.vendor-change-review-dialogs,
    which post to the same routes the list grid uses.
--}}
@php
    $statusLabels = [
        'changed' => __('local_procurement.vendor_review.status_changed'),
        'new' => __('local_procurement.vendor_review.status_new'),
        'unchanged' => __('local_procurement.vendor_review.status_unchanged'),
    ];
@endphp

<div class="ui-vendor-review tw:grid tw:gap-6">
    <p class="ui-vendor-review__intro tw:m-0 tw:max-w-3xl tw:text-ui-sm tw:text-on-surface-variant">{{ __('local_procurement.vendor_review.intro') }}</p>

    @foreach($reviews as $review)
        @php
            $base = $idPrefix.'-cr-'.$review['key'];
            $typeLabel = $review['type_label'];
            $submittedAt = $review['requested_at'] ? $regionalFormatter->timestamp($review['requested_at'], 'datetime') : '—';
        @endphp
        <section class="ui-vendor-review__request tw:grid tw:gap-3" id="{{ $base }}" aria-labelledby="{{ $base }}-title">
            <header class="ui-vendor-review__head tw:grid tw:gap-0.5">
                <h2 id="{{ $base }}-title" class="ui-vendor-review__title tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('local_procurement.vendor_review.request_title', ['type' => $typeLabel]) }}</h2>
                <p class="ui-vendor-review__meta tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                    {{ $review['requester']
                        ? __('local_procurement.vendor_review.submitted_by', ['date' => $submittedAt, 'name' => $review['requester']])
                        : __('local_procurement.vendor_review.submitted', ['date' => $submittedAt]) }}
                </p>
            </header>

            @if($review['diffs'] === [])
                <p class="ui-vendor-review__meta tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('local_procurement.change_details.empty') }}</p>
            @else
                <div class="ui-table-responsive">
                    <table class="ui-table ui-table--sm ui-vendor-review__diff tw:m-0 tw:w-full tw:text-ui-sm tw:align-middle">
                        <caption class="tw:sr-only">{{ __('local_procurement.vendor_review.diff_caption', ['type' => $typeLabel]) }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('local_procurement.change_details.field') }}</th>
                                <th scope="col">{{ __('local_procurement.change_details.current') }}</th>
                                <th scope="col">{{ __('local_procurement.change_details.proposed') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($review['diffs'] as $diff)
                                <tr @class(['ui-vendor-review__row--same tw:text-on-surface-variant' => $diff['status'] === 'unchanged'])>
                                    <th scope="row">{{ $diff['label'] }}</th>
                                    <td>{{ $diff['current'] ?? '—' }}</td>
                                    <td>
                                        <span class="ui-vendor-review__value">{{ $diff['proposed'] ?? __('local_procurement.change_details.cleared') }}</span>
                                        @if($diff['status'] !== 'unchanged')
                                            <span class="ui-vendor-review__marker tw:ms-2 tw:text-ui-xs tw:font-semibold tw:text-primary-text">{{ $statusLabels[$diff['status']] ?? $diff['status'] }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if($review['has_bank_change'])
                @if($review['selected_document'])
                    <p class="ui-vendor-review__doc tw:m-0 tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:text-ui-sm tw:text-on-surface-variant">
                        <span>{{ __('local_procurement.vendor_review.bank_document') }}:</span>
                        <a href="{{ $review['selected_document']['url'] }}" target="_blank" rel="noopener" class="tw:inline-flex tw:items-center tw:gap-1 tw:font-semibold tw:text-primary-text tw:underline">
                            <x-ui.icon name="file-text" size="xs" />
                            <span>{{ $review['selected_document']['name'] }}</span>
                        </a>
                    </p>
                @elseif($review['blocked'])
                    <x-ui.alert tone="error" class="ui-vendor-review__notice">
                        <span id="{{ $base }}-blocked">{{ __('finance_controls.bank_document_missing_for_approval') }}</span>
                    </x-ui.alert>
                @else
                    <x-ui.alert tone="warning" class="ui-vendor-review__notice">
                        {{ __('finance_controls.bank_document_select_for_approval') }}
                    </x-ui.alert>
                @endif
            @endif

            <div class="ui-vendor-review__commands tw:flex tw:flex-wrap tw:justify-end tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-3">
                <x-ui.button
                    type="button"
                    variant="danger-outline"
                    size="sm"
                    data-ui-modal-open="#{{ $base }}-reject"
                    aria-label="{{ __('local_procurement.vendor_review.reject_label', ['type' => $typeLabel]) }}"
                >
                    <x-ui.icon name="x" size="sm" />
                    <span>{{ __('local_procurement.vendor_ui.reject') }}</span>
                </x-ui.button>
                <x-ui.button
                    type="button"
                    variant="primary"
                    size="sm"
                    :disabled="$review['blocked']"
                    data-ui-modal-open="#{{ $base }}-approve"
                    aria-label="{{ __('local_procurement.vendor_review.approve_label', ['type' => $typeLabel]) }}"
                    :aria-describedby="$review['blocked'] ? $base.'-blocked' : null"
                >
                    <x-ui.icon name="check" size="sm" />
                    <span>{{ __('local_procurement.vendor_ui.approve') }}</span>
                </x-ui.button>
            </div>
        </section>
    @endforeach
</div>
