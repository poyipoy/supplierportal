{{--
    Approve / Reject dialogs for partials.vendor-change-review. Rendered outside the record
    workspace so a hidden pane never hides an open dialog. Plain POST forms to the routes the list
    grid already uses; the hidden _review_* fields only tell this page which dialog to reopen with
    the old input and errors after a failed submit (the controllers ignore them).
--}}
@php
    $focusKey = (string) old('_review_request', '');
    $focusAction = (string) old('_review_action', '');
    $reopenDialog = null;
@endphp

@foreach($reviews as $review)
    @php
        $base = $idPrefix.'-cr-'.$review['key'];
        $typeLabel = $review['type_label'];
        $isFocus = $focusKey !== '' && $focusKey === $review['key'];
        $showErrors = $isFocus && $errors->any();
        if ($isFocus && in_array($focusAction, ['approve', 'reject'], true)) {
            $reopenDialog = '#'.$base.'-'.$focusAction;
        }
    @endphp

    @unless($review['blocked'])
        <dialog class="ui-native-dialog ui-density-modal" id="{{ $base }}-approve" aria-labelledby="{{ $base }}-approve-title" closedby="any">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <form method="POST" action="{{ $review['approve_url'] }}">
                    @csrf
                    <input type="hidden" name="_review_request" value="{{ $review['key'] }}">
                    <input type="hidden" name="_review_action" value="approve">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h2 id="{{ $base }}-approve-title" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('local_procurement.vendor_review.approve_title', ['type' => $typeLabel]) }}</h2>
                            <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                        </div>
                        <div class="modal-body tw:grid tw:gap-3 tw:text-ui-sm">
                            @if($showErrors && $focusAction === 'approve')
                                <x-ui.alert tone="error" :title="__('local_procurement.vendor_review.error_heading')">
                                    <x-ui.field-error :messages="$errors->all()" />
                                </x-ui.alert>
                            @endif

                            <p class="tw:m-0 tw:text-on-surface">
                                {{ $review['has_bank_change']
                                    ? __('local_procurement.vendor_review.approve_bank_consequence')
                                    : __('local_procurement.vendor_review.approve_profile_consequence') }}
                            </p>

                            @if($review['document_options'] !== [])
                                <div>
                                    <label for="{{ $base }}-doc" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                        {{ __('finance_controls.bank_document_label') }}
                                        <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                                    </label>
                                    <select id="{{ $base }}-doc" name="bank_confirmation_document_id" class="ui-select ui-select--sm" required>
                                        <option value="">{{ __('local_procurement.vendor_ui.bank_document_select') }}</option>
                                        @foreach($review['document_options'] as $option)
                                            <option value="{{ $option['id'] }}" @selected($isFocus && (string) old('bank_confirmation_document_id') === (string) $option['id'])>{{ $option['name'] }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @elseif($review['selected_document'])
                                <p class="tw:m-0 tw:text-on-surface-variant">
                                    {{ __('local_procurement.vendor_review.bank_document') }}:
                                    <span class="tw:text-on-surface">{{ $review['selected_document']['name'] }}</span>
                                </p>
                            @endif

                            <div>
                                <label for="{{ $base }}-approve-notes" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('local_procurement.vendor_review.notes_label') }}</label>
                                <textarea
                                    id="{{ $base }}-approve-notes"
                                    name="notes"
                                    rows="2"
                                    maxlength="1000"
                                    class="ui-textarea"
                                    aria-describedby="{{ $base }}-approve-notes-help"
                                >{{ $isFocus && $focusAction === 'approve' ? old('notes') : '' }}</textarea>
                                <p id="{{ $base }}-approve-notes-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.vendor_review.notes_help') }}</p>
                            </div>
                        </div>
                        <div class="modal-footer tw:gap-2">
                            <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_procurement.vendor_review.cancel') }}</x-ui.button>
                            <x-ui.button type="submit" variant="primary" size="sm">
                                <x-ui.icon name="check" size="sm" />
                                <span>{{ __('local_procurement.vendor_review.confirm_approve') }}</span>
                            </x-ui.button>
                        </div>
                    </div>
                </form>
            </div>
        </dialog>
    @endunless

    <dialog class="ui-native-dialog ui-density-modal" id="{{ $base }}-reject" aria-labelledby="{{ $base }}-reject-title" closedby="any">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="POST" action="{{ $review['reject_url'] }}">
                @csrf
                <input type="hidden" name="_review_request" value="{{ $review['key'] }}">
                <input type="hidden" name="_review_action" value="reject">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 id="{{ $base }}-reject-title" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('local_procurement.vendor_review.reject_title', ['type' => $typeLabel]) }}</h2>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>
                    <div class="modal-body tw:grid tw:gap-3 tw:text-ui-sm">
                        @if($showErrors && $focusAction === 'reject')
                            <x-ui.alert tone="error" :title="__('local_procurement.vendor_review.error_heading')">
                                <x-ui.field-error :messages="$errors->all()" />
                            </x-ui.alert>
                        @endif

                        <p class="tw:m-0 tw:text-on-surface">{{ __('local_procurement.vendor_review.reject_consequence') }}</p>

                        <div>
                            <label for="{{ $base }}-reject-notes" class="ui-label tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('local_procurement.vendor_review.reject_reason_label') }}
                                <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                            </label>
                            <textarea
                                id="{{ $base }}-reject-notes"
                                name="notes"
                                rows="3"
                                maxlength="1000"
                                required
                                class="ui-textarea"
                                placeholder="{{ __('local_procurement.vendor_ui.reject_example') }}"
                                aria-describedby="{{ $base }}-reject-notes-help"
                            >{{ $isFocus && $focusAction === 'reject' ? old('notes') : '' }}</textarea>
                            <p id="{{ $base }}-reject-notes-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.vendor_review.reject_reason_help') }}</p>
                        </div>
                    </div>
                    <div class="modal-footer tw:gap-2">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_procurement.vendor_review.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="danger" size="sm">
                            <x-ui.icon name="x" size="sm" />
                            <span>{{ __('local_procurement.vendor_review.confirm_reject') }}</span>
                        </x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </dialog>
@endforeach

@if($reopenDialog)
    @push('scripts')
        <script>
            (function () {
                const selector = @json($reopenDialog);
                const openDialog = function () {
                    const dialog = document.querySelector(selector);
                    if (!dialog) return;
                    if (window.AdasiModal && typeof window.AdasiModal.getOrCreateInstance === 'function') {
                        window.AdasiModal.getOrCreateInstance(dialog)?.show();
                    } else if (typeof dialog.showModal === 'function' && !dialog.open) {
                        dialog.showModal();
                    }
                };
                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', openDialog, { once: true });
                } else {
                    openDialog();
                }
            })();
        </script>
    @endpush
@endif
