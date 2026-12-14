@php
    $isEdit = isset($pr) && $pr instanceof \App\Models\PurchaseRequisition;
    $sourcePr = $isEdit ? $pr : ($duplicatePr ?? null);
    $ctx = $prFormContext ?? [
        'requester_code' => auth()->check() ? str_pad((string) auth()->id(), 4, '0', STR_PAD_LEFT) : '',
        'requester_name' => (string) (auth()->user()?->name ?? ''),
        'date_display' => app(\App\Services\RegionalDisplayFormatter::class)->timestamp(\App\Support\BusinessTime::now(), 'date'),
        'time_display' => app(\App\Services\RegionalDisplayFormatter::class)->time(\App\Support\BusinessTime::now()),
        'nav_urls' => ['first' => null, 'prev' => null, 'next' => null, 'last' => null],
    ];
    $navUrls = $ctx['nav_urls'] ?? ['first' => null, 'prev' => null, 'next' => null, 'last' => null];

    $tab1Keys = ['period_id', 'supplier_ids', 'supplier_ids.*', 'supplier_id'];
    $tab2Keys = ['port_of_discharge', 'incoterm'];
    $tab3Keys = ['notes'];

    $countErrors = static function (array $keys) use ($errors): int {
        if (! isset($errors) || ! $errors->any()) return 0;
        $total = 0;
        foreach ($keys as $key) {
            if ($errors->has($key)) $total++;
        }
        return $total;
    };

    $tab1Errors = $countErrors($tab1Keys);
    $tab2Errors = $countErrors($tab2Keys);
    $tab3Errors = $countErrors($tab3Keys);

    $initialTab = 'requisition';
    if ($tab1Errors === 0 && $tab2Errors > 0) {
        $initialTab = 'details';
    } elseif ($tab1Errors === 0 && $tab2Errors === 0 && $tab3Errors > 0) {
        $initialTab = 'remarks';
    }

    $currentNotes = old('notes', $sourcePr?->notes ?? '');
    $canImport = ! $isEdit || $pr->status === 'draft';
    $canDelete = $isEdit && in_array($pr->status, ['draft', 'rejected'], true);
    $backUrl = \App\Support\PurchasingNavigation::backUrl('purchasing.requisitions.index');
    $statusLabel = $isEdit
        ? ($pr->status === 'rejected' ? __('purchasing.copy.rejected_revision_required') : __('purchasing.copy.draft'))
        : __('purchasing.copy.draft');
    $statusTone = $isEdit && $pr->status === 'rejected' ? 'error' : 'neutral';
    $prNumberDisplay = $isEdit && filled($pr->pr_number) ? $pr->pr_number : __('purchasing.copy.draft');
    $selectedPeriodId = (string) old('period_id', $sourcePr?->period_id ?? '');
    $selectedPeriodObj = $selectedPeriodId !== '' ? collect($periods ?? [])->first(fn ($p) => (string) $p->id === $selectedPeriodId) : null;
    $selectedPeriodLabel = $selectedPeriodObj ? (string) $selectedPeriodObj->display_label : '';
@endphp

{{-- Top Infor LN Form Command Bar (tdpur2600m000 parity) --}}
<div class="ui-infor-form__command-bar" role="toolbar" aria-label="{{ __('purchasing.infor.form_toolbar_label') }}">
    <div class="ui-infor-form__command-group">
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-cmd="save-exit"
            data-ui-tooltip="{{ __('purchasing.infor.save_and_exit_tip') }}"
            aria-label="{{ __('purchasing.infor.save_and_exit') }}"
        >
            <x-ui.icon name="save-x" size="sm" aria-hidden="true" />
        </button>
        <button
            type="button"
            id="btnSaveDraft"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-cmd="save"
            data-ui-tooltip="{{ __('purchasing.infor.save_tip') }}"
            aria-label="{{ __('purchasing.infor.save') }}"
        >
            <x-ui.icon name="save" size="sm" aria-hidden="true" />
        </button>
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-cmd="revert"
            aria-disabled="true"
            data-ui-tooltip="{{ __('purchasing.infor.revert_tip') }}"
            aria-label="{{ __('purchasing.infor.revert') }}"
        >
            <x-ui.icon name="undo-2" size="sm" aria-hidden="true" />
        </button>
    </div>

    <span class="ui-infor-form__command-sep" aria-hidden="true"></span>

    <div class="ui-infor-form__command-group">
        <a
            href="{{ route('purchasing.requisitions.create') }}"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-cmd="new"
            data-ui-tooltip="{{ __('purchasing.infor.new_pr_tip') }}"
            aria-label="{{ __('purchasing.infor.new_pr') }}"
        >
            <x-ui.icon name="file-plus-2" size="sm" aria-hidden="true" />
        </a>
        @if($isEdit)
            <a
                href="{{ route('purchasing.requisitions.create', ['duplicate' => $pr->getRouteKey()]) }}"
                class="ui-infor-form__cmd-btn ui-focus-ring"
                data-ui-tooltip="{{ __('purchasing.infor.duplicate_pr_tip') }}"
                aria-label="{{ __('purchasing.infor.duplicate_pr') }}"
            >
                <x-ui.icon name="copy-plus" size="sm" aria-hidden="true" />
            </a>
        @endif
        @if($canDelete)
            <button
                type="button"
                class="ui-infor-form__cmd-btn ui-infor-form__cmd-btn--danger ui-focus-ring"
                data-pr-cmd="delete-pr"
                data-ui-tooltip="{{ __('purchasing.copy.delete_requisition') }}"
                aria-label="{{ __('purchasing.copy.delete_requisition') }}"
            >
                <x-ui.icon name="trash-2" size="sm" aria-hidden="true" />
            </button>
        @endif
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-cmd="refresh"
            data-ui-tooltip="{{ __('purchasing.infor.refresh_totals_tip') }}"
            aria-label="{{ __('purchasing.infor.refresh_totals') }}"
        >
            <x-ui.icon name="refresh-cw" size="sm" aria-hidden="true" />
        </button>
        <a
            href="{{ route('purchasing.requisitions.import-template') }}"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-form-export
            data-allow-dirty="true"
            data-no-loader
            data-form="#prForm"
            data-url="{{ route('purchasing.requisitions.export-form') }}"
            data-fallback-url="{{ route('purchasing.requisitions.import-template') }}"
            data-ui-tooltip="{{ __('purchasing.infor.export_excel_tip') }}"
            aria-label="{{ __('purchasing.infor.export_excel') }}"
        >
            <x-ui.icon name="printer" size="sm" aria-hidden="true" />
        </a>
    </div>

    @if($isEdit)
        <span class="ui-infor-form__command-sep" aria-hidden="true"></span>
        <div class="ui-infor-form__command-group">
            @foreach([
                ['key' => 'first', 'icon' => 'chevron-first', 'label' => __('table.records.first_record')],
                ['key' => 'prev', 'icon' => 'chevron-left', 'label' => __('table.records.previous_record')],
                ['key' => 'next', 'icon' => 'chevron-right', 'label' => __('table.records.next_record')],
                ['key' => 'last', 'icon' => 'chevron-last', 'label' => __('table.records.last_record')],
            ] as $navBtn)
                @if($navUrls[$navBtn['key']])
                    <a
                        href="{{ $navUrls[$navBtn['key']] }}"
                        class="ui-infor-form__cmd-btn ui-focus-ring"
                        data-ui-tooltip="{{ $navBtn['label'] }}"
                        aria-label="{{ $navBtn['label'] }}"
                    >
                        <x-ui.icon :name="$navBtn['icon']" size="sm" aria-hidden="true" />
                    </a>
                @else
                    <button
                        type="button"
                        class="ui-infor-form__cmd-btn ui-focus-ring"
                        aria-disabled="true"
                        data-ui-tooltip="{{ $navBtn['label'] }}"
                        aria-label="{{ $navBtn['label'] }}"
                    >
                        <x-ui.icon :name="$navBtn['icon']" size="sm" aria-hidden="true" />
                    </button>
                @endif
            @endforeach
        </div>
    @endif

    <span class="ui-infor-form__command-sep" aria-hidden="true"></span>

    <div class="ui-infor-form__command-group">
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-cmd="text"
            data-ui-tooltip="{{ __('purchasing.infor.jump_to_remarks_tip') }}"
            aria-label="{{ __('purchasing.infor.jump_to_remarks') }}"
        >
            <x-ui.icon name="notebook-text" size="sm" aria-hidden="true" />
        </button>

        {{-- Views Menu --}}
        <div class="dropdown">
            <button
                type="button"
                class="ui-infor-form__cmd-btn ui-focus-ring"
                data-ui-dropdown-trigger
                popovertarget="prInforViewsMenu"
                aria-controls="prInforViewsMenu"
                aria-haspopup="menu"
                aria-expanded="false"
            >
                <span>{{ __('table.toolbar.views') }}</span>
                <x-ui.icon name="chevron-down" size="xs" aria-hidden="true" />
            </button>
            <ul id="prInforViewsMenu" popover="auto" data-ui-dropdown-menu class="dropdown-menu">
                <li>
                    <button type="button" class="dropdown-item" data-pr-cmd="toggle-header">
                        <x-ui.icon name="panel-top" size="sm" class="tw:me-1.5" aria-hidden="true" />
                        {{ __('purchasing.infor.toggle_header_pane') }}
                    </button>
                </li>
                <li>
                    <button type="button" class="dropdown-item" data-pr-cmd="reset-splitter">
                        <x-ui.icon name="rotate-ccw" size="sm" class="tw:me-1.5" aria-hidden="true" />
                        {{ __('purchasing.infor.reset_splitter') }}
                    </button>
                </li>
            </ul>
        </div>

        {{-- References Menu --}}
        <div class="dropdown">
            <button
                type="button"
                class="ui-infor-form__cmd-btn ui-focus-ring"
                data-ui-dropdown-trigger
                popovertarget="prInforRefsMenu"
                aria-controls="prInforRefsMenu"
                aria-haspopup="menu"
                aria-expanded="false"
            >
                <span>{{ __('table.toolbar.references') }}</span>
                <x-ui.icon name="chevron-down" size="xs" aria-hidden="true" />
            </button>
            <ul id="prInforRefsMenu" popover="auto" data-ui-dropdown-menu class="dropdown-menu">
                <li>
                    <a class="dropdown-item" href="{{ $backUrl }}">
                        <x-ui.icon name="list" size="sm" class="tw:me-1.5" aria-hidden="true" />
                        {{ __('purchasing.infor.back_to_requisitions') }}
                    </a>
                </li>
                @if($isEdit)
                    <li>
                        <a class="dropdown-item" href="{{ route('purchasing.requisitions.show', $pr) }}">
                            <x-ui.icon name="eye" size="sm" class="tw:me-1.5" aria-hidden="true" />
                            {{ __('purchasing.copy.view_details') }}
                        </a>
                    </li>
                @endif
            </ul>
        </div>

        {{-- Actions Menu --}}
        <div class="dropdown">
            <button
                type="button"
                class="ui-infor-form__cmd-btn ui-focus-ring"
                data-ui-dropdown-trigger
                popovertarget="prInforActionsMenu"
                aria-controls="prInforActionsMenu"
                aria-haspopup="menu"
                aria-expanded="false"
            >
                <span>{{ __('table.toolbar.commands') }}</span>
                <x-ui.icon name="chevron-down" size="xs" aria-hidden="true" />
            </button>
            <ul id="prInforActionsMenu" popover="auto" data-ui-dropdown-menu class="dropdown-menu">
                @if($canImport)
                    <li>
                        <button type="button" class="dropdown-item" data-ui-modal-open="#prImportModal">
                            <x-ui.icon name="file-spreadsheet" size="sm" class="tw:me-1.5" aria-hidden="true" />
                            {{ __('purchasing.copy.import_excel') }}
                        </button>
                    </li>
                @endif
                <li>
                    <a
                        class="dropdown-item"
                        href="{{ route('purchasing.requisitions.import-template') }}"
                        data-pr-form-export
                        data-allow-dirty="true"
                        data-no-loader
                        data-form="#prForm"
                        data-url="{{ route('purchasing.requisitions.export-form') }}"
                        data-fallback-url="{{ route('purchasing.requisitions.import-template') }}"
                    >
                        <x-ui.icon name="file-down" size="sm" class="tw:me-1.5" aria-hidden="true" />
                        {{ __('purchasing.copy.download_template') }}
                    </a>
                </li>
                <li>
                    <button type="button" class="dropdown-item" data-ui-modal-open="#{{ $supplierModalId }}">
                        <x-ui.icon name="users" size="sm" class="tw:me-1.5" aria-hidden="true" />
                        {{ __('purchasing.copy.select_invited_suppliers') }}
                    </button>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li>
                    <button type="button" class="dropdown-item" data-pr-cmd="submit-pr">
                        <x-ui.icon name="send" size="sm" class="tw:me-1.5" aria-hidden="true" />
                        {{ __('purchasing.copy.submit') }}
                    </button>
                </li>
            </ul>
        </div>

        <button
            type="button"
            id="btnSubmitPr"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-cmd="submit-pr"
        >
            <x-ui.icon name="send" size="sm" aria-hidden="true" />
            <span>{{ __('purchasing.copy.submit') }}</span>
        </button>
    </div>

    <span class="ui-infor-form__command-spacer"></span>

    <div class="ui-infor-form__command-group">
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-cmd="help"
            data-ui-tooltip="{{ __('table.toolbar.help') }} (?)"
            aria-label="{{ __('table.toolbar.help') }}"
        >
            <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
        </button>
    </div>
</div>

{{-- 3 Horizontal Underline Header Tabs (Images 3, 4, 5 parity) --}}
<div class="ui-infor-form__tabs" role="tablist" aria-label="{{ __('purchasing.infor.header_tabs_label') }}">
    <button
        type="button"
        role="tab"
        id="pr-tab-requisition"
        data-pr-tab="requisition"
        aria-controls="pr-panel-requisition"
        aria-selected="{{ $initialTab === 'requisition' ? 'true' : 'false' }}"
        tabindex="{{ $initialTab === 'requisition' ? '0' : '-1' }}"
        class="ui-infor-form__tab ui-focus-ring {{ $initialTab === 'requisition' ? 'is-active' : '' }}"
    >
        <span>{{ __('purchasing.infor.tab_requisition') }}</span>
        @if($tab1Errors > 0)
            <span class="ui-infor-form__tab-errors" aria-label="{{ __('purchasing.infor.tab_error_count', ['count' => $tab1Errors]) }}">{{ $tab1Errors }}</span>
        @endif
    </button>

    <button
        type="button"
        role="tab"
        id="pr-tab-details"
        data-pr-tab="details"
        aria-controls="pr-panel-details"
        aria-selected="{{ $initialTab === 'details' ? 'true' : 'false' }}"
        tabindex="{{ $initialTab === 'details' ? '0' : '-1' }}"
        class="ui-infor-form__tab ui-focus-ring {{ $initialTab === 'details' ? 'is-active' : '' }}"
    >
        <span>{{ __('purchasing.infor.tab_details') }}</span>
        @if($tab2Errors > 0)
            <span class="ui-infor-form__tab-errors" aria-label="{{ __('purchasing.infor.tab_error_count', ['count' => $tab2Errors]) }}">{{ $tab2Errors }}</span>
        @endif
    </button>

    <button
        type="button"
        role="tab"
        id="pr-tab-remarks"
        data-pr-tab="remarks"
        aria-controls="pr-panel-remarks"
        aria-selected="{{ $initialTab === 'remarks' ? 'true' : 'false' }}"
        tabindex="{{ $initialTab === 'remarks' ? '0' : '-1' }}"
        class="ui-infor-form__tab ui-focus-ring {{ $initialTab === 'remarks' ? 'is-active' : '' }}"
    >
        <span>{{ __('purchasing.infor.tab_remarks') }}</span>
        @if($tab3Errors > 0)
            <span class="ui-infor-form__tab-errors" aria-label="{{ __('purchasing.infor.tab_error_count', ['count' => $tab3Errors]) }}">{{ $tab3Errors }}</span>
        @endif
    </button>
</div>

{{-- Header Pane Content --}}
<div id="prHeaderPane" class="ui-infor-form__header-pane" data-pr-header-pane>
    {{-- Tab 1: Requisition (General + Control) --}}
    <div
        id="pr-panel-requisition"
        role="tabpanel"
        aria-labelledby="pr-tab-requisition"
        data-pr-tab-panel="requisition"
        @if($initialTab !== 'requisition') hidden @endif
    >
        <div class="ui-infor-form__columns">
            <div>
                <h2 class="ui-infor-form__group-title">{{ __('purchasing.infor.group_general') }}</h2>
                <div class="ui-infor-form__field-rows">
                    <div class="ui-infor-form__field-row">
                        <label for="period_id" class="ui-infor-form__field-label"><span class="tw:text-error" aria-hidden="true">*</span>{{ __('purchasing.copy.quotation_period') }}</label>
                        <div>
                            <x-ui.browse-field
                                entity="periods"
                                name="period_id"
                                id="period_id"
                                mode="select"
                                value-key="id"
                                :value="$selectedPeriodId"
                                :display-value="$selectedPeriodLabel"
                                :placeholder="__('purchasing.copy.select_period')"
                                :required="true"
                                :clearable="false"
                                input-class="pr-period-field"
                                class="ui-infor-form__control ui-infor-form__control--md"
                            />
                            @error('period_id')
                                <div class="tw:text-error tw:text-ui-xs tw:mt-1">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <div class="ui-infor-form__field-row">
                        <span class="ui-infor-form__field-label">{{ __('purchasing.infor.requester') }}</span>
                        <div class="ui-infor-form__control-pair">
                            <span class="ui-infor-form__readonly-box ui-infor-form__control--sm ui-tabular-nums">{{ $ctx['requester_code'] }}</span>
                            <span class="ui-infor-form__description">{{ $ctx['requester_name'] }}</span>
                        </div>
                    </div>

                    <div class="ui-infor-form__field-row">
                        <span id="{{ $supplierModalId }}RowLabel" class="ui-infor-form__field-label">{{ __('purchasing.copy.supplier_audience') }}</span>
                        <div class="tw:min-w-0">
                            @include('purchasing.pr._supplier_picker_modal', [
                                'modalId' => $supplierModalId,
                                'suppliers' => $suppliers,
                                'selectedSupplierIds' => $selectedSupplierIds,
                                'inline' => true,
                            ])
                        </div>
                    </div>
                </div>
            </div>

            <div>
                <h2 class="ui-infor-form__group-title">{{ __('purchasing.infor.group_control') }}</h2>
                <div class="ui-infor-form__field-rows">
                    <div class="ui-infor-form__field-row">
                        <span class="ui-infor-form__field-label">{{ __('purchasing.infor.requisition_date') }}</span>
                        <div class="ui-infor-form__control-pair">
                            <span class="ui-infor-form__readonly-box ui-infor-form__control--sm ui-tabular-nums">
                                <span>{{ $ctx['date_display'] }}</span>
                                <x-ui.icon name="calendar" size="sm" class="ui-infor-form__lookup-icon" aria-hidden="true" />
                            </span>
                            <span class="ui-infor-form__readonly-box ui-infor-form__control--xs ui-tabular-nums">
                                <span>{{ $ctx['time_display'] }}</span>
                                <x-ui.icon name="clock" size="sm" class="ui-infor-form__lookup-icon" aria-hidden="true" />
                            </span>
                        </div>
                    </div>

                    <div class="ui-infor-form__field-row">
                        <span class="ui-infor-form__field-label">{{ __('purchasing.copy.pr_no') }}</span>
                        <div class="ui-infor-form__control-pair">
                            <span class="ui-infor-form__readonly-box ui-infor-form__control--md ui-tabular-nums">{{ $prNumberDisplay }}</span>
                        </div>
                    </div>

                    <div class="ui-infor-form__field-row">
                        <span class="ui-infor-form__field-label">{{ __('purchasing.copy.status') }}</span>
                        <div class="ui-infor-form__control-pair">
                            <x-ui.status-chip :tone="$statusTone">{{ $statusLabel }}</x-ui.status-chip>
                        </div>
                    </div>

                    <div class="ui-infor-form__field-row">
                        <span class="ui-infor-form__field-label ui-infor-form__field-label--bare" aria-hidden="true"></span>
                        <div class="ui-infor-form__control-pair">
                            <button
                                type="button"
                                class="ui-infor-form__text-toggle ui-focus-ring"
                                data-pr-cmd="text"
                                aria-label="{{ __('purchasing.infor.text_indicator') }}: {{ __('purchasing.infor.text_label') }}"
                            >
                                <span class="ui-infor-form__text-dot {{ filled($currentNotes) ? 'is-filled' : '' }}" data-pr-text-dot aria-hidden="true"></span>
                                <span>{{ __('purchasing.infor.text_label') }}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Tab 2: Requisition Details (Delivery & Logistics) --}}
    <div
        id="pr-panel-details"
        role="tabpanel"
        aria-labelledby="pr-tab-details"
        data-pr-tab-panel="details"
        @if($initialTab !== 'details') hidden @endif
    >
        <h2 class="ui-infor-form__group-title">{{ __('purchasing.infor.group_delivery') }}</h2>
        <div class="tw:grid tw:gap-4 tw:sm:grid-cols-2 tw:max-w-2xl">
            @include('purchasing.pr._logistics_fields', ['pr' => $sourcePr])
        </div>
    </div>

    {{-- Tab 3: Remarks & Summary --}}
    <div
        id="pr-panel-remarks"
        role="tabpanel"
        aria-labelledby="pr-tab-remarks"
        data-pr-tab-panel="remarks"
        @if($initialTab !== 'remarks') hidden @endif
    >
        <div class="ui-infor-form__columns">
            <div>
                <h2 class="ui-infor-form__group-title">{{ __('purchasing.copy.additional_remarks_notes') }}</h2>
                <x-ui.textarea
                    name="notes"
                    id="notes"
                    :label="__('purchasing.copy.additional_remarks_notes')"
                    :value="$currentNotes"
                    rows="4"
                    :placeholder="__('purchasing.copy.e_g_required_delivery_cikarang_plant_strict_thickness_tolerance')"
                />
            </div>

            <div>
                <h2 class="ui-infor-form__group-title">{{ __('purchasing.infor.group_summary') }}</h2>
                <div class="ui-infor-form__field-rows">
                    <div class="ui-infor-form__field-row">
                        <span class="ui-infor-form__field-label">{{ __('procurement.totals.total_qty') }}</span>
                        <span class="ui-infor-form__readonly-box ui-tabular-nums" data-pr-summary-qty>0</span>
                    </div>
                    <div class="ui-infor-form__field-row">
                        <span class="ui-infor-form__field-label">{{ __('procurement.totals.total_kg') }}</span>
                        <span class="ui-infor-form__readonly-box ui-tabular-nums" data-pr-summary-kg>0 kg</span>
                    </div>
                    @if($canImport)
                        <div class="ui-infor-form__field-row">
                            <span class="ui-infor-form__field-label">{{ __('purchasing.copy.import_data') }}</span>
                            <div class="ui-infor-form__control-pair">
                                @include('purchasing.pr._import_controls')
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Horizontal Splitter between Header Tabs and Requisition Lines --}}
<x-ui.splitter
    orientation="horizontal"
    class="ui-workbench360__splitter"
    data-pr-splitter
    controls="prHeaderPane"
    :min="20"
    :max="62"
    :value="36"
    valuetext="36%"
    :label="__('purchasing.infor.resize_header_lines')"
/>
<span class="tw:sr-only" aria-live="polite" data-pr-splitter-live></span>

{{-- Requisition Lines Satellite Header + Mini-Toolbar --}}
<div class="ui-infor-form__lines-tab-strip">
    <div class="ui-infor-form__lines-tab">
        <span>{{ __('purchasing.infor.tab_lines') }}</span>
    </div>
    <span class="tw:text-ui-xs tw:text-on-surface-variant" data-pr-checked-count aria-live="polite"></span>
</div>

<div class="ui-infor-form__lines-toolbar" role="toolbar" aria-label="{{ __('purchasing.infor.lines_toolbar_label') }}">
    <div class="ui-infor-form__command-group">
        <button
            type="button"
            id="btnAddRow"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-ui-tooltip="{{ __('purchasing.infor.new_line_tip') }}"
            aria-label="{{ __('purchasing.copy.add_material') }}"
        >
            <x-ui.icon name="file-plus-2" size="sm" aria-hidden="true" />
        </button>
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-line-cmd="duplicate"
            aria-disabled="true"
            data-ui-tooltip="{{ __('purchasing.infor.duplicate_lines_tip') }}"
            aria-label="{{ __('purchasing.infor.duplicate_lines') }}"
        >
            <x-ui.icon name="copy-plus" size="sm" aria-hidden="true" />
        </button>
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-infor-form__cmd-btn--danger ui-focus-ring"
            data-pr-line-cmd="delete"
            aria-disabled="true"
            data-ui-tooltip="{{ __('purchasing.infor.delete_lines_tip') }}"
            aria-label="{{ __('purchasing.infor.delete_lines') }}"
        >
            <x-ui.icon name="trash-2" size="sm" aria-hidden="true" />
        </button>
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-line-cmd="refresh-totals"
            data-ui-tooltip="{{ __('purchasing.infor.refresh_totals_tip') }}"
            aria-label="{{ __('purchasing.infor.refresh_totals') }}"
        >
            <x-ui.icon name="refresh-cw" size="sm" aria-hidden="true" />
        </button>
        <a
            href="{{ route('purchasing.requisitions.import-template') }}"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-form-export
            data-allow-dirty="true"
            data-no-loader
            data-form="#prForm"
            data-url="{{ route('purchasing.requisitions.export-form') }}"
            data-fallback-url="{{ route('purchasing.requisitions.import-template') }}"
            data-ui-tooltip="{{ __('purchasing.infor.export_excel_tip') }}"
            aria-label="{{ __('purchasing.infor.export_excel') }}"
        >
            <x-ui.icon name="printer" size="sm" aria-hidden="true" />
        </a>
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-line-cmd="toggle-find"
            data-ui-tooltip="{{ __('table.toolbar.find') }}"
            aria-label="{{ __('table.toolbar.find') }}"
            aria-haspopup="dialog"
            aria-controls="prLinesSearchDialog"
            aria-pressed="false"
        >
            <x-ui.icon name="search" size="sm" aria-hidden="true" />
        </button>
    </div>

    <span class="ui-infor-form__command-sep" aria-hidden="true"></span>

    <div class="ui-infor-form__command-group">
        @foreach([
            ['dir' => 'first', 'icon' => 'chevron-first', 'label' => __('table.records.first_record')],
            ['dir' => 'prev', 'icon' => 'chevron-left', 'label' => __('table.records.previous_record')],
            ['dir' => 'next', 'icon' => 'chevron-right', 'label' => __('table.records.next_record')],
            ['dir' => 'last', 'icon' => 'chevron-last', 'label' => __('table.records.last_record')],
        ] as $lnav)
            <button
                type="button"
                class="ui-infor-form__cmd-btn ui-focus-ring"
                data-pr-line-nav="{{ $lnav['dir'] }}"
                data-ui-tooltip="{{ $lnav['label'] }}"
                aria-label="{{ $lnav['label'] }}"
            >
                <x-ui.icon :name="$lnav['icon']" size="sm" aria-hidden="true" />
            </button>
        @endforeach
    </div>

    <span class="ui-infor-form__command-sep" aria-hidden="true"></span>

    <div class="ui-infor-form__command-group">
        <button
            type="button"
            class="ui-infor-form__cmd-btn ui-focus-ring"
            data-pr-line-cmd="remark"
            data-ui-tooltip="{{ __('purchasing.copy.edit_remark') }}"
            aria-label="{{ __('purchasing.copy.edit_remark') }}"
        >
            <x-ui.icon name="notebook-text" size="sm" aria-hidden="true" />
        </button>

        <div class="dropdown">
            <button
                type="button"
                class="ui-infor-form__cmd-btn ui-focus-ring"
                data-ui-dropdown-trigger
                popovertarget="prLinesActionsMenu"
                aria-controls="prLinesActionsMenu"
                aria-haspopup="menu"
                aria-expanded="false"
            >
                <span>{{ __('table.toolbar.commands') }}</span>
                <x-ui.icon name="chevron-down" size="xs" aria-hidden="true" />
            </button>
            <ul id="prLinesActionsMenu" popover="auto" data-ui-dropdown-menu class="dropdown-menu">
                <li>
                    <button type="button" class="dropdown-item" data-pr-line-cmd="toggle-filter-row">
                        <x-ui.icon name="list-filter" size="sm" class="ui-filter-icon-on tw:me-1.5" hidden aria-hidden="true" />
                        <x-ui.icon name="list-filter-off" size="sm" class="ui-filter-icon-off tw:me-1.5" aria-hidden="true" />
                        <span data-pr-filter-row-label data-show-label="{{ __('table.toolbar.show_filter_row') }}" data-hide-label="{{ __('table.toolbar.hide_filter_row') }}">{{ __('table.toolbar.hide_filter_row') }}</span>
                    </button>
                </li>
                <li>
                    <button type="button" class="dropdown-item" data-pr-line-cmd="clear-filters">
                        <x-ui.icon name="filter-x" size="sm" class="tw:me-1.5" aria-hidden="true" />
                        {{ __('table.toolbar.clear_filters') }}
                    </button>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li>
                    <button type="button" class="dropdown-item" data-pr-line-cmd="select-all">
                        <x-ui.icon name="check-square" size="sm" class="tw:me-1.5" aria-hidden="true" />
                        {{ __('purchasing.copy.select_all') }}
                    </button>
                </li>
                <li>
                    <button type="button" class="dropdown-item" data-pr-line-cmd="clear-selection">
                        <x-ui.icon name="square" size="sm" class="tw:me-1.5" aria-hidden="true" />
                        {{ __('purchasing.copy.clear_all') }}
                    </button>
                </li>
            </ul>
        </div>
    </div>
</div>
<div class="ui-filter-chips ui-infor-form__line-chips" data-pr-line-chips hidden></div>

{{-- Translations for pr-infor-form.js --}}
@php
    $prInforI18n = [
        'selected_lines' => __('purchasing.infor.selected_lines'),
        'revert_title' => __('purchasing.infor.revert_title'),
        'revert_text' => __('purchasing.infor.revert_text'),
        'revert_confirm' => __('purchasing.infor.revert'),
        'delete_pr_title' => __('purchasing.copy.are_you_sure_you_want_to_delete'),
        'delete_pr_text' => __('purchasing.copy.this_material_requisition_will_be_permanently_deleted'),
        'delete_lines_title' => __('purchasing.infor.delete_lines_confirm'),
        'confirm_delete' => __('purchasing.audit_ui.confirm_delete'),
        'cancel' => __('purchasing.copy.cancel'),
        'search_chip_key' => __('table.search_dialog.active_chip_key'),
        'clear_active_search' => __('table.search_dialog.clear_active_search'),
        'line_columns' => [
            'line' => __('purchasing.infor.line_column'),
            'material' => __('purchasing.copy.material'),
            'hs_code' => 'HS Code',
            'grade' => __('purchasing.copy.grade'),
            'shape' => __('purchasing.copy.shape'),
            'quantity' => __('purchasing.copy.order_quantity'),
            'unit' => __('purchasing.copy.unit'),
            'remark' => __('purchasing.copy.remark'),
        ],
    ];
@endphp
<script type="application/json" data-pr-infor-i18n>@json($prInforI18n)</script>

{{-- Form Keyboard Shortcuts Dialog --}}
<dialog id="prFormShortcutsDialog" class="ui-native-dialog ui-density-modal" aria-labelledby="prFormShortcutsTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 id="prFormShortcutsTitle" class="modal-title tw:text-ui-base tw:font-bold">{{ __('purchasing.infor.shortcuts_title') }}</h2>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('purchasing.copy.close') }}"></button>
            </div>
            <div class="modal-body tw:p-4">
                <dl class="tw:grid tw:grid-cols-[auto_1fr] tw:gap-x-4 tw:gap-y-2 tw:text-ui-xs tw:m-0">
                    <dt><kbd class="ui-kbd">e</kbd></dt><dd class="tw:m-0">{{ __('purchasing.infor.save_and_exit') }}</dd>
                    <dt><kbd class="ui-kbd">s</kbd></dt><dd class="tw:m-0">{{ __('purchasing.infor.save') }}</dd>
                    <dt><kbd class="ui-kbd">z</kbd></dt><dd class="tw:m-0">{{ __('purchasing.infor.revert') }}</dd>
                    <dt><kbd class="ui-kbd">c</kbd></dt><dd class="tw:m-0">{{ __('purchasing.infor.new_pr') }}</dd>
                    <dt><kbd class="ui-kbd">u</kbd></dt><dd class="tw:m-0">{{ __('purchasing.infor.refresh_totals') }}</dd>
                    <dt><kbd class="ui-kbd">?</kbd></dt><dd class="tw:m-0">{{ __('table.toolbar.help') }}</dd>
                </dl>
            </div>
        </div>
    </div>
</dialog>

<x-ui.infor-search-dialog id="prLinesSearchDialog" :title="__('purchasing.infor.tab_lines')" />
