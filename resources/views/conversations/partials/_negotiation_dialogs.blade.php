@php
    $tomorrowDate = \App\Support\BusinessTime::today()->addDay()->toDateString();
    $defaultDueDate = \App\Support\BusinessTime::today()
        ->addDays(\App\Support\Negotiation\NegotiationFeatures::defaultResponseDays())
        ->toDateString();
    $todayDate = \App\Support\BusinessTime::today()->toDateString();
    $currentTerms = is_array($state['current'] ?? null) ? $state['current'] : [];
@endphp

@if($isBuyerSide)
    {{-- Counter-offer Dialog (NEG-24, Buyer only) --}}
    <dialog class="ui-native-dialog ui-density-modal" id="negCounterDialog" data-neg-dialog="counter" aria-labelledby="negCounterDialogTitle">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable tw:max-w-4xl">
            <form class="modal-content" data-track-unsaved="false" onsubmit="return false">
                <input type="hidden" name="expected_offer_version" value="{{ $offerVersion ?? '' }}" data-neg-expected-version>
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="negCounterDialogTitle" data-neg-dialog-title class="modal-title tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface">
                        {{ __('negotiation_workspace.dialogs.titles.counter') }}
                    </h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="md" :label="__('negotiation_workspace.dialogs.close')" data-ui-modal-close />
                </div>

                <div class="modal-body tw:flex tw:flex-col tw:gap-4">
                    <div class="neg-dialog__feedback" data-neg-dialog-feedback role="alert" hidden></div>

                    <div data-neg-counter-lines></div>
                    <p class="neg-dialog__estimate ui-tabular-nums" data-neg-counter-estimate>
                        {{ __('negotiation_workspace.dialogs.estimated_total') }}
                    </p>

                    <div class="ui-field-grid">
                        <div class="tw:grid tw:gap-1.5">
                            <label for="neg-counter-payment-terms" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('negotiation_workspace.dialogs.payment_terms_label') }}
                            </label>
                            <input
                                id="neg-counter-payment-terms"
                                type="text"
                                name="terms[payment_terms]"
                                maxlength="255"
                                value="{{ $currentTerms['payment_terms'] ?? '' }}"
                                class="ui-input"
                            >
                        </div>

                        <x-ui.date-picker
                            name="terms[estimated_delivery]"
                            id="neg-counter-estimated-delivery"
                            :label="__('negotiation_workspace.dialogs.estimated_delivery_label')"
                            :value="$currentTerms['estimated_delivery'] ?? null"
                        />

                        <x-ui.date-picker
                            name="terms[validity_period]"
                            id="neg-counter-validity-period"
                            :label="__('negotiation_workspace.dialogs.validity_period_label')"
                            :value="$currentTerms['validity_period'] ?? null"
                            :min="$todayDate"
                        />

                        <x-ui.date-picker
                            name="response_due_date"
                            id="neg-counter-response-due"
                            :label="__('negotiation_workspace.dialogs.response_due_date_label')"
                            :value="$defaultDueDate"
                            :min="$tomorrowDate"
                        />
                    </div>

                    <div class="tw:grid tw:gap-1.5">
                        <label for="neg-counter-note" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('negotiation_workspace.dialogs.note_optional') }}
                        </label>
                        <textarea id="neg-counter-note" name="note" rows="2" maxlength="1000" class="ui-textarea" data-neg-note></textarea>
                    </div>
                </div>

                <div class="modal-footer tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
                    <x-ui.button type="button" variant="ghost" class="tw:min-h-10" data-neg-cancel data-ui-modal-close>
                        {{ __('negotiation_workspace.dialogs.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-conflict-compare hidden>
                        {{ __('negotiation_workspace.dialogs.view_changes', ['from' => $offerVersion ?? 1, 'to' => ($offerVersion ?? 1) + 1]) }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-submit>
                        {{ __('negotiation_workspace.dialogs.confirm_counter') }}
                    </x-ui.button>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Request Revision Dialog (NEG-24, Buyer only) --}}
    <dialog class="ui-native-dialog ui-density-modal" id="negRevisionDialog" data-neg-dialog="revision" aria-labelledby="negRevisionDialogTitle">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" data-track-unsaved="false" onsubmit="return false">
                <input type="hidden" name="expected_offer_version" value="{{ $offerVersion ?? '' }}" data-neg-expected-version>
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="negRevisionDialogTitle" data-neg-dialog-title class="modal-title tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface">
                        {{ __('negotiation_workspace.dialogs.titles.revision') }}
                    </h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="md" :label="__('negotiation_workspace.dialogs.close')" data-ui-modal-close />
                </div>

                <div class="modal-body tw:flex tw:flex-col tw:gap-4">
                    <div class="neg-dialog__feedback" data-neg-dialog-feedback role="alert" hidden></div>

                    <div class="tw:grid tw:gap-1.5">
                        <label for="neg-revision-note" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('negotiation_workspace.dialogs.note_label') }}
                        </label>
                        <textarea id="neg-revision-note" name="note" rows="3" maxlength="1000" required class="ui-textarea" data-neg-note></textarea>
                    </div>

                    <x-ui.date-picker
                        name="response_due_date"
                        id="neg-revision-response-due"
                        :label="__('negotiation_workspace.dialogs.response_due_date_label')"
                        :min="$todayDate"
                    />
                </div>

                <div class="modal-footer tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
                    <x-ui.button type="button" variant="ghost" class="tw:min-h-10" data-neg-cancel data-ui-modal-close>
                        {{ __('negotiation_workspace.dialogs.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-conflict-compare hidden>
                        {{ __('negotiation_workspace.dialogs.view_changes', ['from' => $offerVersion ?? 1, 'to' => ($offerVersion ?? 1) + 1]) }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-submit>
                        {{ __('negotiation_workspace.dialogs.confirm_revision') }}
                    </x-ui.button>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Accept Offer Dialog (NEG-24, Buyer only, initial focus on Cancel) --}}
    <dialog class="ui-native-dialog ui-density-modal" id="negAcceptDialog" data-neg-dialog="accept" aria-labelledby="negAcceptDialogTitle">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" data-track-unsaved="false" onsubmit="return false">
                <input type="hidden" name="expected_offer_version" value="{{ $offerVersion ?? '' }}" data-neg-expected-version>
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="negAcceptDialogTitle" data-neg-dialog-title class="modal-title tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface">
                        {{ __('negotiation_workspace.dialogs.titles.accept') }}
                    </h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="md" :label="__('negotiation_workspace.dialogs.close')" data-ui-modal-close />
                </div>

                <div class="modal-body tw:flex tw:flex-col tw:gap-4">
                    <div class="neg-dialog__feedback" data-neg-dialog-feedback role="alert" hidden></div>
                    <div class="neg-dialog__summary" data-neg-dialog-summary></div>
                    <div class="tw:grid tw:gap-1.5">
                        <label for="neg-accept-note" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('negotiation_workspace.dialogs.note_optional') }}
                        </label>
                        <textarea id="neg-accept-note" name="note" rows="2" maxlength="1000" class="ui-textarea" data-neg-note></textarea>
                    </div>
                </div>

                <div class="modal-footer tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
                    <x-ui.button type="button" variant="ghost" class="tw:min-h-10" data-neg-cancel data-ui-modal-close autofocus>
                        {{ __('negotiation_workspace.dialogs.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-conflict-compare hidden>
                        {{ __('negotiation_workspace.dialogs.view_changes', ['from' => $offerVersion ?? 1, 'to' => ($offerVersion ?? 1) + 1]) }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-submit>
                        {{ __('negotiation_workspace.dialogs.actions.accept') }}
                    </x-ui.button>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Reject Offer Dialog (NEG-24, Buyer only, initial focus on Cancel) --}}
    <dialog class="ui-native-dialog ui-density-modal" id="negRejectDialog" data-neg-dialog="reject" aria-labelledby="negRejectDialogTitle">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" data-track-unsaved="false" onsubmit="return false">
                <input type="hidden" name="expected_offer_version" value="{{ $offerVersion ?? '' }}" data-neg-expected-version>
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="negRejectDialogTitle" data-neg-dialog-title class="modal-title tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface">
                        {{ __('negotiation_workspace.dialogs.titles.reject') }}
                    </h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="md" :label="__('negotiation_workspace.dialogs.close')" data-ui-modal-close />
                </div>

                <div class="modal-body tw:flex tw:flex-col tw:gap-4">
                    <div class="neg-dialog__feedback" data-neg-dialog-feedback role="alert" hidden></div>
                    <div class="tw:grid tw:gap-1.5">
                        <label for="neg-reject-note" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('negotiation_workspace.dialogs.reason_label') }}
                        </label>
                        <textarea id="neg-reject-note" name="note" rows="3" maxlength="1000" required class="ui-textarea" data-neg-note></textarea>
                    </div>
                </div>

                <div class="modal-footer tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
                    <x-ui.button type="button" variant="ghost" class="tw:min-h-10" data-neg-cancel data-ui-modal-close autofocus>
                        {{ __('negotiation_workspace.dialogs.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-conflict-compare hidden>
                        {{ __('negotiation_workspace.dialogs.view_changes', ['from' => $offerVersion ?? 1, 'to' => ($offerVersion ?? 1) + 1]) }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="danger" class="tw:min-h-10" data-neg-submit>
                        {{ __('negotiation_workspace.dialogs.actions.reject') }}
                    </x-ui.button>
                </div>
            </form>
        </div>
    </dialog>

    {{-- Approval Decision Dialog (NEG-24, Buyer only: approve / return / withdraw) --}}
    <dialog class="ui-native-dialog ui-density-modal" id="negApprovalDialog" data-neg-dialog="approval" aria-labelledby="negApprovalDialogTitle">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" data-track-unsaved="false" onsubmit="return false">
                <input type="hidden" name="expected_offer_version" value="{{ $offerVersion ?? '' }}" data-neg-expected-version>
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="negApprovalDialogTitle" data-neg-dialog-title class="modal-title tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface">
                        {{ __('negotiation_workspace.dialogs.titles.approval_approve') }}
                    </h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="md" :label="__('negotiation_workspace.dialogs.close')" data-ui-modal-close />
                </div>

                <div class="modal-body tw:flex tw:flex-col tw:gap-4">
                    <div class="neg-dialog__feedback" data-neg-dialog-feedback role="alert" hidden></div>
                    <div class="tw:grid tw:gap-1.5" data-neg-approval-reason-wrap>
                        <label for="neg-approval-reason" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('negotiation_workspace.dialogs.reason_label') }}
                        </label>
                        <textarea id="neg-approval-reason" name="reason" rows="3" maxlength="1000" class="ui-textarea" data-neg-note></textarea>
                    </div>
                </div>

                <div class="modal-footer tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
                    <x-ui.button type="button" variant="ghost" class="tw:min-h-10" data-neg-cancel data-ui-modal-close autofocus>
                        {{ __('negotiation_workspace.dialogs.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-conflict-compare hidden>
                        {{ __('negotiation_workspace.dialogs.view_changes', ['from' => $offerVersion ?? 1, 'to' => ($offerVersion ?? 1) + 1]) }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-submit>
                        {{ __('negotiation_workspace.dialogs.actions.approve') }}
                    </x-ui.button>
                </div>
            </form>
        </div>
    </dialog>
@else
    {{-- Supplier Counter Response Dialog (NEG-24, Supplier only: accept_counter / hold_offer) --}}
    <dialog class="ui-native-dialog ui-density-modal" id="negRespondDialog" data-neg-dialog="respond" aria-labelledby="negRespondDialogTitle">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" data-track-unsaved="false" onsubmit="return false">
                <input type="hidden" name="expected_offer_version" value="{{ $offerVersion ?? '' }}" data-neg-expected-version>
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 id="negRespondDialogTitle" data-neg-dialog-title class="modal-title tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface">
                        {{ __('negotiation_workspace.dialogs.titles.respond_accept_counter') }}
                    </h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="md" :label="__('negotiation_workspace.dialogs.close')" data-ui-modal-close />
                </div>

                <div class="modal-body tw:flex tw:flex-col tw:gap-4">
                    <div class="neg-dialog__feedback" data-neg-dialog-feedback role="alert" hidden></div>
                    <div class="tw:grid tw:gap-1.5">
                        <label for="neg-respond-note" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('negotiation_workspace.dialogs.note_optional') }}
                        </label>
                        <textarea id="neg-respond-note" name="note" rows="2" maxlength="1000" class="ui-textarea" data-neg-note></textarea>
                    </div>
                </div>

                <div class="modal-footer tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
                    <x-ui.button type="button" variant="ghost" class="tw:min-h-10" data-neg-cancel data-ui-modal-close autofocus>
                        {{ __('negotiation_workspace.dialogs.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-conflict-compare hidden>
                        {{ __('negotiation_workspace.dialogs.view_changes', ['from' => $offerVersion ?? 1, 'to' => ($offerVersion ?? 1) + 1]) }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" class="tw:min-h-10" data-neg-submit>
                        {{ __('negotiation_workspace.dialogs.actions.accept_counter') }}
                    </x-ui.button>
                </div>
            </form>
        </div>
    </dialog>
@endif

