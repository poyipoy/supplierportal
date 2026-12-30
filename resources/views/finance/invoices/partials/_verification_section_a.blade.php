@php
    $supplierProfile = $invoice->supplier?->supplier;
    $isPkp = (bool) ($supplierProfile?->is_pkp ?? false);
    $vendorCategory = $supplierProfile?->vendor_category;
    $isJasa = $vendorCategory === 'Jasa';
    $hasThreeWayVariance = $invoice->hasThreeWayVariance();

    $checkRows = [
        [
            'field' => 'invoice_check',
            'noteField' => 'invoice_notes',
            'label' => __('finance.labels.doc_invoice_stamp'),
            'placeholder' => __('finance.invoice_ui.check_notes'),
            'allowNA' => false,
            'naLabel' => '',
            'forceNA' => false,
            'defaultNA' => false,
            'eligibleValue' => 'OK',
            'varianceRequired' => false,
            'ruleHint' => null,
            'docJump' => 'invoice',
            'docLabel' => __('local_invoice.documents.types.invoice'),
        ],
        [
            'field' => 'tax_invoice_check',
            'noteField' => 'tax_invoice_notes',
            'label' => __('finance.labels.doc_tax_required'),
            'placeholder' => __('finance.copy_review.tax_notes'),
            'allowNA' => true,
            'naLabel' => __('finance.invoice_ui.not_applicable_pkp'),
            'forceNA' => ! $isPkp,
            'defaultNA' => ! $isPkp,
            'eligibleValue' => $isPkp ? 'OK' : 'NOT_APPLICABLE',
            'varianceRequired' => false,
            'ruleHint' => ! $isPkp
                ? __('finance.verify_ui.rule_non_pkp_auto')
                : ($invoice->tax_invoice_number ? 'NSFP: '.$invoice->tax_invoice_number : null),
            'docJump' => 'tax_invoice',
            'docLabel' => __('local_invoice.documents.types.tax_invoice'),
        ],
        [
            'field' => 'po_check',
            'noteField' => 'po_notes',
            'label' => __('finance.labels.doc_po_match'),
            'placeholder' => __('local_procurement.labels.po_notes'),
            'allowNA' => false,
            'naLabel' => '',
            'forceNA' => false,
            'defaultNA' => false,
            'eligibleValue' => 'OK',
            'varianceRequired' => false,
            'ruleHint' => $invoice->po_number ? 'PO: '.$invoice->po_number : null,
            'docJump' => 'purchase_order',
            'docLabel' => __('local_invoice.documents.types.purchase_order'),
        ],
        [
            'field' => 'delivery_note_check',
            'noteField' => 'delivery_note_notes',
            'label' => __('finance.labels.doc_dn_required'),
            'placeholder' => __('finance.copy_review.delivery_notes'),
            'allowNA' => true,
            'naLabel' => __('finance.invoice_ui.not_applicable_services'),
            'forceNA' => false,
            'defaultNA' => $isJasa,
            'eligibleValue' => $isJasa ? 'NOT_APPLICABLE' : 'OK',
            'varianceRequired' => false,
            'ruleHint' => $isJasa ? __('finance.verify_ui.rule_jasa_optional') : null,
            'docJump' => 'delivery_note',
            'docLabel' => __('local_invoice.documents.types.delivery_note'),
        ],
        [
            'field' => 'gr_check',
            'noteField' => 'gr_notes',
            'label' => __('finance.labels.doc_gr_confirm'),
            'placeholder' => __('local_procurement.labels.gr_notes'),
            'allowNA' => false,
            'naLabel' => '',
            'forceNA' => false,
            'defaultNA' => false,
            'eligibleValue' => 'OK',
            'varianceRequired' => $hasThreeWayVariance,
            'ruleHint' => $hasThreeWayVariance
                ? __('finance.three_way_match.validation.variance_notes_required')
                : ($invoice->gr_reference ? 'GR: '.$invoice->gr_reference : null),
            'docJump' => 'goods_receipt',
            'docLabel' => __('local_invoice.documents.types.goods_receipt'),
        ],
    ];
@endphp

<section class="ui-invoice-verify__panel" id="section-a" aria-labelledby="section-a-title">
    <div class="ui-invoice-verify__section-head">
        <div class="ui-invoice-verify__section-title-group">
            <h2 id="section-a-title" class="ui-invoice-verify__section-title">{{ __('finance.labels.document_checks') }}</h2>
            <p class="ui-invoice-verify__section-sub">{{ __('finance.verify_ui.section_a_summary_hint') }}</p>
        </div>

        <div class="ui-invoice-verify__section-tools">
            <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant ui-tabular-nums" data-fv-progress-text></span>

            @if($verification?->is_section_a_passed)
                <x-ui.status-chip tone="success" size="sm">
                    {{ __('finance.invoice_ui.passed') }}
                </x-ui.status-chip>
            @endif

            @unless($isLocked)
                <x-ui.button type="button" variant="outline" size="sm" data-fv-mark-all-ok>
                    <x-ui.icon name="check-check" size="sm" />
                    <span>{{ __('finance.verify_ui.mark_eligible_ok') }}</span>
                </x-ui.button>
            @endunless
        </div>
    </div>

    @if($isLocked)
        <x-ui.alert tone="info" :band="true">
            <span>
                <strong>{{ __('finance.invoice_ui.section_a_locked') }}</strong>
                {{ __('finance.invoice_ui.locked_details', [
                    'name' => $verification?->verifier?->name ?? '-',
                    'date' => $verification?->verified_at ? $regionalFormatter->businessTime($verification->verified_at) : '-',
                ]) }}
            </span>
        </x-ui.alert>
    @endif

    <form id="form-verify-section-a" method="POST" action="{{ route('finance.invoices.verify-section-a', $invoice) }}">
        @csrf

        <div class="tw:px-3 tw:pt-2" data-fv-form-error hidden>
            <x-ui.alert tone="error">
                <span data-fv-form-error-text></span>
            </x-ui.alert>
        </div>

        <fieldset @disabled($isLocked) class="ui-invoice-verify__fieldset-reset">
            <div class="ui-invoice-verify__checks-head" aria-hidden="true">
                <span>{{ __('finance.verify_ui.col_item') }}</span>
                <span>{{ __('finance.verify_ui.col_decision') }}</span>
                <span>{{ __('finance.verify_ui.col_notes') }}</span>
            </div>

            <div class="ui-invoice-verify__checks">
                @foreach($checkRows as $row)
                    @php
                        $field = $row['field'];
                        $noteField = $row['noteField'];
                        $savedVal = (string) old($field, $verification->{$field} ?? '');
                        if ($row['forceNA']) {
                            $selectedVal = 'NOT_APPLICABLE';
                        } elseif ($savedVal !== '') {
                            $selectedVal = $savedVal;
                        } elseif ($row['defaultNA']) {
                            $selectedVal = 'NOT_APPLICABLE';
                        } else {
                            $selectedVal = '';
                        }
                        $noteValue = (string) old($noteField, $verification->{$noteField} ?? '');
                        $hasFieldError = $errors->has($field) || $errors->has($noteField);
                        $noteExpanded = $selectedVal === 'NOT_OK'
                            || $row['varianceRequired']
                            || trim($noteValue) !== ''
                            || $hasFieldError;
                        $noteId = 'note-'.$noteField;
                        $noteBoxId = 'note-box-'.$noteField;
                    @endphp

                    <div
                        class="ui-invoice-verify__check-row"
                        data-fv-check-row
                        data-check-field="{{ $field }}"
                        data-eligible-value="{{ $row['eligibleValue'] }}"
                        data-row-variance="{{ $row['varianceRequired'] ? 'true' : 'false' }}"
                        data-has-error="{{ $hasFieldError ? 'true' : 'false' }}"
                    >
                        <div class="ui-invoice-verify__check-info">
                            <span id="label-{{ $field }}" class="ui-invoice-verify__check-title">{{ $row['label'] }}</span>
                            @if($row['ruleHint'])
                                <span class="ui-invoice-verify__check-hint ui-tabular-nums">
                                    @if($row['varianceRequired'])
                                        <x-ui.icon name="triangle-alert" size="xs" class="tw:text-error tw:shrink-0" />
                                    @endif
                                    <span>{{ $row['ruleHint'] }}</span>
                                </span>
                            @endif
                        </div>

                        <fieldset class="ui-invoice-verify__fieldset-reset ui-invoice-verify__segmented" aria-labelledby="label-{{ $field }}">
                            <legend class="tw:sr-only">{{ $row['label'] }}</legend>

                            <label class="ui-invoice-verify__choice">
                                <input
                                    type="radio"
                                    class="tw:sr-only"
                                    name="{{ $field }}"
                                    value="OK"
                                    @checked($selectedVal === 'OK')
                                    @disabled($row['forceNA'])
                                    required
                                >
                                <x-ui.icon name="check" size="xs" aria-hidden="true" />
                                <span>{{ __('finance.verify_ui.ok_label') }}</span>
                            </label>

                            <label class="ui-invoice-verify__choice">
                                <input
                                    type="radio"
                                    class="tw:sr-only"
                                    name="{{ $field }}"
                                    value="NOT_OK"
                                    @checked($selectedVal === 'NOT_OK')
                                    @disabled($row['forceNA'])
                                >
                                <x-ui.icon name="x" size="xs" aria-hidden="true" />
                                <span>{{ __('finance.verify_ui.not_ok_label') }}</span>
                            </label>

                            @if($row['allowNA'])
                                <label class="ui-invoice-verify__choice" title="{{ $row['naLabel'] }}">
                                    <input
                                        type="radio"
                                        class="tw:sr-only"
                                        name="{{ $field }}"
                                        value="NOT_APPLICABLE"
                                        aria-label="{{ $row['naLabel'] }}"
                                        @checked($selectedVal === 'NOT_APPLICABLE')
                                    >
                                    <span>{{ __('finance.verify_ui.na_label') }}</span>
                                </label>
                            @endif
                        </fieldset>

                        <div class="ui-invoice-verify__row-actions">
                            <button
                                type="button"
                                class="ui-invoice-verify__doc-jump ui-focus-ring"
                                data-fv-doc-jump="{{ $row['docJump'] }}"
                                title="{{ __('finance.verify_ui.inspect_doc_title', ['doc' => $row['docLabel']]) }}"
                            >
                                <x-ui.icon name="file-search" size="xs" aria-hidden="true" />
                                <span>{{ __('finance.verify_ui.inspect_doc') }}</span>
                            </button>

                            <button
                                type="button"
                                class="ui-invoice-verify__note-toggle ui-focus-ring"
                                data-fv-note-toggle
                                aria-controls="{{ $noteBoxId }}"
                                aria-expanded="{{ $noteExpanded ? 'true' : 'false' }}"
                                @if($noteExpanded) hidden @endif
                            >
                                {{ __('finance.verify_ui.add_note') }}
                            </button>
                        </div>

                        <div
                            id="{{ $noteBoxId }}"
                            class="ui-invoice-verify__check-notes"
                            data-fv-note-box
                            @if(! $noteExpanded) hidden @endif
                        >
                            <div
                                class="ui-invoice-verify__note-meta @if($row['varianceRequired'] || $selectedVal === 'NOT_OK') ui-invoice-verify__note-meta--required @endif"
                                data-fv-note-meta
                                data-label-required="{{ __('finance.verify_ui.note_required_not_ok') }}"
                                data-label-variance="{{ __('finance.verify_ui.note_required_variance') }}"
                                data-label-optional="{{ __('finance.verify_ui.notes_present_badge') }}"
                            >
                                @if($row['varianceRequired'])
                                    {{ __('finance.verify_ui.note_required_variance') }}
                                @elseif($selectedVal === 'NOT_OK')
                                    {{ __('finance.verify_ui.note_required_not_ok') }}
                                @else
                                    {{ __('finance.verify_ui.notes_present_badge') }}
                                @endif
                            </div>

                            <label for="{{ $noteId }}" class="tw:sr-only">{{ $row['label'] }} - {{ __('finance.verify_ui.col_notes') }}</label>
                            <textarea
                                id="{{ $noteId }}"
                                name="{{ $noteField }}"
                                rows="2"
                                maxlength="2000"
                                class="ui-textarea ui-invoice-verify__note-input @error($noteField) is-invalid @enderror"
                                placeholder="{{ $row['placeholder'] }}"
                                @if(($row['varianceRequired'] || $selectedVal === 'NOT_OK') && ! $isLocked) required aria-required="true" @endif
                            >{{ $noteValue }}</textarea>
                            <x-ui.field-error :messages="$errors->get($noteField)" />
                        </div>
                    </div>
                @endforeach
            </div>
        </fieldset>

        @unless($isLocked)
            <div class="ui-invoice-verify__section-footer">
                <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.invoice_ui.section_a_help') }}</span>
                <x-ui.button id="btn-submit-section-a" type="submit" variant="primary" size="sm">
                    <x-ui.icon name="save" size="sm" />
                    <span data-fv-submit-label>{{ __('finance.actions.save_a') }}</span>
                </x-ui.button>
            </div>
        @endunless
    </form>
</section>

