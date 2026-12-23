@php
    $readinessMessage = $isLocked
        ? __('finance.invoice_ui.locked_details', [
            'name' => $verification?->verifier?->name ?? '—',
            'date' => $verification?->verified_at ? $regionalFormatter->businessTime($verification->verified_at) : '—',
        ])
        : (! $sectionAPassed
            ? __('finance.verify_ui.readiness_blocked_a')
            : (! $sectionBPassed
                ? __('finance.verify_ui.readiness_blocked_b')
                : __('finance.verify_ui.readiness_ready')));
@endphp

<section class="ui-invoice-verify__decision-bar" aria-labelledby="verify-readiness-title">
    <div class="ui-invoice-verify__decision-status">
        <div class="ui-invoice-verify__decision-chips">
            <h2 id="verify-readiness-title" class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">
                {{ __('finance.verify_ui.readiness_title') }}
            </h2>

            <x-ui.status-chip :tone="$sectionAPassed ? 'success' : 'warning'" size="sm" data-fv-chip-a>
                {{ $sectionAPassed ? __('finance.verify_ui.section_a_short_passed') : __('finance.verify_ui.section_a_short_pending') }}
            </x-ui.status-chip>

            <x-ui.status-chip :tone="$sectionBPassed ? 'success' : 'neutral'" size="sm" data-fv-chip-b>
                {{ $sectionBPassed ? __('finance.verify_ui.section_b_short_passed') : __('finance.verify_ui.section_b_short_pending') }}
            </x-ui.status-chip>
        </div>

        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" data-fv-readiness-message>
            {{ $readinessMessage }}
        </p>
    </div>

    @if($canDecide)
        <div class="ui-invoice-verify__decision-actions">
            <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#revisionModal">
                <x-ui.icon name="rotate-ccw" size="sm" />
                <span>{{ __('finance.verify_ui.decision_revision_btn') }}</span>
            </x-ui.button>

            @if($canReject)
                <x-ui.button type="button" variant="danger-outline" size="sm" data-ui-modal-open="#rejectModal">
                    <x-ui.icon name="x-circle" size="sm" />
                    <span>{{ __('finance.verify_ui.decision_reject_btn') }}</span>
                </x-ui.button>
            @endif

            <x-ui.button
                id="btn-verify-approve-ready-to-pay"
                type="button"
                variant="primary"
                size="sm"
                :disabled="!$canApprove"
            >
                <x-ui.icon name="check-circle" size="sm" />
                <span>{{ __('finance.invoice_ui.approve') }}</span>
            </x-ui.button>
        </div>
    @endif
</section>
