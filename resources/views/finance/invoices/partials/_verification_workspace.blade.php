@php
    $sectionAPassed = (bool) ($verification?->is_section_a_passed ?? false);
    $sectionBPassed = (bool) ($verification?->is_section_b_passed ?? false);
    $canApprove = $canDecide && $sectionAPassed && $sectionBPassed;

    $dppCents = (int) bcmul((string) ($invoice->invoice_amount ?? '0'), '100', 0);
    $invoicePpnCents = (int) bcmul((string) ($invoice->tax_amount ?? '0'), '100', 0);

    $stepDefinitions = [
        [
            'key' => 'cashier',
            'num' => '1',
            'title' => __('finance.verify_ui.step_cashier'),
            'state' => 'done',
            'stateText' => __('finance.verify_ui.step_state_done'),
        ],
        [
            'key' => 'section_a',
            'num' => '2',
            'title' => __('finance.verify_ui.step_section_a'),
            'state' => $isLocked ? 'done' : ($sectionAPassed ? 'done' : 'current'),
            'stateText' => ($isLocked || $sectionAPassed) ? __('finance.verify_ui.step_state_done') : __('finance.verify_ui.step_state_current'),
        ],
        [
            'key' => 'section_b',
            'num' => '3',
            'title' => __('finance.verify_ui.step_section_b'),
            'state' => $isLocked ? 'done' : ($sectionBPassed ? 'done' : ($sectionAPassed ? 'current' : 'pending')),
            'stateText' => ($isLocked || $sectionBPassed)
                ? __('finance.verify_ui.step_state_done')
                : ($sectionAPassed ? __('finance.verify_ui.step_state_current') : __('finance.verify_ui.step_state_pending')),
        ],
        [
            'key' => 'ready',
            'num' => '4',
            'title' => __('finance.verify_ui.step_ready'),
            'state' => $isLocked ? 'locked' : ($canApprove ? 'current' : 'pending'),
            'stateText' => $isLocked
                ? __('finance.verify_ui.step_state_locked')
                : ($canApprove ? __('finance.verify_ui.step_state_current') : __('finance.verify_ui.step_state_pending')),
        ],
    ];
@endphp

<div
    class="ui-invoice-verify"
    data-finance-invoice-verification
    data-section-a-passed="{{ $sectionAPassed ? 'true' : 'false' }}"
    data-section-b-passed="{{ $sectionBPassed ? 'true' : 'false' }}"
    data-is-locked="{{ $isLocked ? 'true' : 'false' }}"
    data-dpp-cents="{{ $dppCents }}"
    data-invoice-ppn-cents="{{ $invoicePpnCents }}"
    data-label-progress="{{ __('finance.verify_ui.progress_checked') }}"
    data-label-add-note="{{ __('finance.verify_ui.add_note') }}"
    data-label-hide-note="{{ __('finance.verify_ui.hide_note') }}"
    data-label-step-done="{{ __('finance.verify_ui.step_state_done') }}"
    data-label-step-current="{{ __('finance.verify_ui.step_state_current') }}"
    data-label-step-pending="{{ __('finance.verify_ui.step_state_pending') }}"
    data-label-ppn-synced="{{ __('finance.verify_ui.ppn_synced_hint') }}"
    data-label-ppn-manual="{{ __('finance.verify_ui.ppn_manual_hint') }}"
    data-label-readiness-blocked-a="{{ __('finance.verify_ui.readiness_blocked_a') }}"
    data-label-readiness-blocked-b="{{ __('finance.verify_ui.readiness_blocked_b') }}"
    data-label-readiness-ready="{{ __('finance.verify_ui.readiness_ready') }}"
    data-label-section-a-passed="{{ __('finance.verify_ui.section_a_short_passed') }}"
    data-label-section-a-pending="{{ __('finance.verify_ui.section_a_short_pending') }}"
    data-label-section-b-passed="{{ __('finance.verify_ui.section_b_short_passed') }}"
    data-label-section-b-pending="{{ __('finance.verify_ui.section_b_short_pending') }}"
    data-label-split-focus="{{ __('finance.verify_ui.split_focus_btn') }}"
    data-label-split-standard="{{ __('finance.verify_ui.split_standard_btn') }}"
    data-label-empty-category="{{ __('finance.verify_ui.doc_empty_category') }}"
    data-label-file-count="{{ __('finance.verify_ui.doc_file_label') }}"
    data-label-pph-formula="{{ __('finance.verify_ui.pph23_calc_formula') }}"
    data-label-saving="{{ __('finance.verify_ui.step_saving') }}"
>
    <div class="tw:sr-only" aria-live="polite" data-fv-live></div>

    @if($isLocked)
        <x-ui.alert tone="info" :band="true" :title="__('local_invoice.labels.read_only')">
            {{ __('finance.invoice_ui.locked_details', [
                'name' => $verification?->verifier?->name ?? '—',
                'date' => $verification?->verified_at ? $regionalFormatter->businessTime($verification->verified_at) : '—',
            ]) }}
        </x-ui.alert>
    @endif

    <div class="ui-invoice-verify__toolbar-strip">
        <nav aria-label="{{ __('finance.verify_ui.stepper_label') }}" class="ui-invoice-verify__stepper tw:flex-1">
            @foreach($stepDefinitions as $step)
                <div class="ui-invoice-verify__step" data-fv-step="{{ $step['key'] }}" data-step-state="{{ $step['state'] }}">
                    <span class="ui-invoice-verify__step-icon" aria-hidden="true">
                        @if($step['state'] === 'done')
                            <x-ui.icon name="check" size="xs" />
                        @elseif($step['state'] === 'locked')
                            <x-ui.icon name="lock" size="xs" />
                        @else
                            {{ $step['num'] }}
                        @endif
                    </span>
                    <span class="ui-invoice-verify__step-meta">
                        <span class="ui-invoice-verify__step-title">{{ $step['title'] }}</span>
                        <span class="ui-invoice-verify__step-state" data-fv-step-state-text>{{ $step['stateText'] }}</span>
                    </span>
                </div>
            @endforeach
        </nav>

        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
            <div class="ui-invoice-verify__mobile-toggle">
                <x-ui.button
                    type="button"
                    variant="outline"
                    size="sm"
                    data-fv-mobile-toggle
                    aria-expanded="false"
                    aria-controls="invoice-verify-reference-aside"
                >
                    <x-ui.icon name="file-text" size="xs" />
                    <span>{{ __('finance.verify_ui.doc_toggle_panel') }}</span>
                </x-ui.button>
            </div>

            <x-ui.button
                type="button"
                variant="outline"
                size="sm"
                data-fv-split-toggle
                aria-pressed="false"
            >
                <x-ui.icon name="maximize-2" size="xs" />
                <span data-fv-split-label>{{ __('finance.verify_ui.split_focus_btn') }}</span>
            </x-ui.button>
        </div>
    </div>

    <div class="ui-invoice-verify__grid">
        <div class="ui-invoice-verify__main">
            @include('finance.invoices.partials._verification_section_a', [
                'invoice' => $invoice,
                'verification' => $verification,
                'isLocked' => $isLocked,
                'regionalFormatter' => $regionalFormatter,
            ])

            @include('finance.invoices.partials._verification_section_b', [
                'invoice' => $invoice,
                'verification' => $verification,
                'isLocked' => $isLocked,
                'sectionAPassed' => $sectionAPassed,
                'dppCents' => $dppCents,
                'invoicePpnCents' => $invoicePpnCents,
            ])

            @include('finance.invoices.partials._verification_decision_bar', [
                'invoice' => $invoice,
                'verification' => $verification,
                'isLocked' => $isLocked,
                'canDecide' => $canDecide,
                'canReject' => $canReject,
                'sectionAPassed' => $sectionAPassed,
                'sectionBPassed' => $sectionBPassed,
                'canApprove' => $canApprove,
                'regionalFormatter' => $regionalFormatter,
            ])
        </div>

        <aside
            id="invoice-verify-reference-aside"
            class="ui-invoice-verify__aside"
            data-fv-aside
            data-mobile-collapsed="true"
            aria-label="{{ __('finance.verify_ui.context_title') }}"
        >
            @include('finance.invoices.partials._verification_reference_pane', [
                'invoice' => $invoice,
                'bank' => $bank,
                'latestRev' => $latestRev,
                'rupiah' => $rupiah,
                'regionalFormatter' => $regionalFormatter,
            ])
        </aside>
    </div>
</div>
