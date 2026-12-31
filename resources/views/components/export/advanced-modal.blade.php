@props(['exportKey', 'action', 'suppliers' => [], 'periods' => [], 'materials' => [], 'filterOptions' => [], 'initialFilters' => [], 'filterSelectors' => [], 'table' => null, 'triggerId' => null, 'triggers' => 'inline', 'gridSource' => null, 'gridMap' => []])
@php
    // `triggers="external"`: the Quick/Advanced items live in <x-export.grid-menu> inside the grid command bar.
    $externalTriggers = $triggers === 'external';
    $resolvedGridSource = is_string($gridSource) && preg_match('/^#?[A-Za-z][A-Za-z0-9_-]*$/', $gridSource) === 1 ? $gridSource : null;
    $uid = 'advanced-export-'.str_replace('.', '-', $exportKey);
    $definition = \App\Support\Export\ExportDefinitions::get($exportKey);
    $fields = $definition->filterSchema();
    $hasStartDate = collect($fields)->contains('name', 'start_date');
    // Infor LN zoom for Period and Search; a role or export without one keeps the searchable dropdown.
    $periodZoom = auth()->user() !== null && app(\App\Support\Ui\LookupRegistry::class)->allows(auth()->user(), 'periods');
    $documentZoom = \App\Support\Export\ExportDocumentLookup::supports($definition);
    // The other dialog filters narrow the Search zoom; they are read when it opens.
    $documentZoomParams = collect($fields)
        ->reject(fn (array $field): bool => $field['type'] === 'multi-select' || in_array($field['name'], ['search', 'q'], true))
        ->mapWithKeys(fn (array $field): array => [$field['name'] => '#'.$uid.'-'.$field['name'].($field['type'] === 'period' && $periodZoom ? '_value' : '')])
        ->all();
    $initialDefinition = \App\Support\Export\ExportDefinitions::toClientCatalog($definition);
    $copy = collect([
        'loading', 'failed', 'default_columns', 'saved', 'duplicated', 'required', 'save_failed', 'invalid_columns',
        'visible_summary', 'active_column', 'column_position', 'move_left', 'move_right', 'hide_required', 'hide_last',
        'hidden_none', 'restore_before', 'restore_end', 'hidden_restored', 'column_hidden', 'columns_reset',
        'drag_position', 'drag_cancelled', 'keyboard_hint', 'unhide', 'personal_presets', 'team_presets',
        'search_matches', 'search_no_matches', 'search_hidden_matches', 'all_columns_shown', 'minimal_columns_shown',
        'preview_loading', 'preview_summary', 'preview_empty', 'preview_exceeds', 'preview_failed', 'grid_unmapped_filters',
    ])->mapWithKeys(fn ($key) => [$key => __('exports.advanced.'.$key)])->all();
@endphp
<div data-advanced-export data-export-key="{{ $exportKey }}" data-definition-url="{{ route('exports.definitions.show', $exportKey) }}"
     data-presets-url="{{ route('export-presets.index') }}" data-preset-store-url="{{ route('export-presets.store') }}"
     data-preview-url="{{ route('exports.preview-count') }}"
     data-default-csv-delimiter="{{ app()->getLocale() === 'id' ? ';' : ',' }}"
     data-initial-definition='@json($initialDefinition)'
     data-filter-selectors='@json($filterSelectors)' data-initial-filters='@json($initialFilters)' data-export-copy='@json($copy)' data-export-table="{{ $table }}"
     data-export-triggers="{{ $externalTriggers ? 'external' : 'inline' }}"
     {{-- Flush surface: the external-trigger host only carries the dialog, so it must not take a stack row (trailing gap under the grid). --}}
     @if($externalTriggers && \App\Support\Ui\Surface::flush()) class="ui-export-host tw:contents" @endif
     @if($resolvedGridSource) data-export-grid-source="{{ $resolvedGridSource }}" data-export-grid-map='@json(is_array($gridMap) ? $gridMap : [])' @endif>
    @unless($externalTriggers)
    <div class="tw:flex tw:items-center tw:gap-2">
        <x-ui.button type="button" :id="$triggerId" variant="outline" size="sm" data-ui-modal-open="#{{ $uid }}" data-export-open>
            <x-ui.icon name="file-spreadsheet" size="sm" />{{ __('exports.advanced.title') }}
        </x-ui.button>
        <x-ui.button type="button" variant="outline" size="sm" data-export-quick><x-ui.icon name="download" size="sm" />{{ __('exports.advanced.quick') }}</x-ui.button>
    </div>
    @endunless
    {{-- Infor LN utility dialog (shared .ui-infor-dialog skin): title bar, command bar, "?" help, tabs, status bar. --}}
    <dialog class="ui-native-dialog ui-infor-dialog ui-export-designer-modal" id="{{ $uid }}" aria-labelledby="{{ $uid }}-title" aria-describedby="{{ $uid }}-help" closedby="any">
        <div class="modal-dialog modal-dialog-scrollable">
            <form action="{{ $action }}" method="POST" data-advanced-export-form data-managed-submit data-no-loader data-track-unsaved="false">
                @csrf
                <div class="modal-content">
                    <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                        <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="{{ $uid }}-title" tabindex="-1">{{ __('exports.advanced.title') }}</h2>
                        <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('common.actions.close')" data-ui-modal-close />
                    </div>

                    <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('exports.advanced.commands_label') }}">
                        <div class="ui-infor-dialog__commands-group">
                            <button type="submit" class="ui-ag-command ui-motion ui-focus-ring" data-export-submit disabled><span class="ui-ag-command__label tw:font-bold">{{ __('exports.advanced.export') }}</span></button>
                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close><span class="ui-ag-command__label">{{ __('common.actions.close') }}</span></button>
                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-export-retry hidden><x-ui.icon name="refresh-cw" size="xs" aria-hidden="true" /><span class="ui-ag-command__label">{{ __('exports.advanced.retry') }}</span></button>
                        </div>
                        <div class="ui-infor-dialog__commands-group">
                            <div class="ui-export-preset-picker">
                                <label for="{{ $uid }}-preset" class="ui-infor-dialog__label">{{ __('exports.advanced.preset_label') }}</label>
                                <div class="ui-export-preset-picker__control"><select id="{{ $uid }}-preset" data-export-preset class="ui-select ui-select--sm"></select></div>
                            </div>
                            <button type="button" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" aria-label="{{ __('table.toolbar.help') }}" aria-expanded="false" aria-controls="{{ $uid }}-help-panel" data-ui-tooltip="{{ __('table.toolbar.help') }}" data-infor-help-toggle><x-ui.icon name="circle-help" size="sm" aria-hidden="true" /></button>
                        </div>
                    </div>

                    <div id="{{ $uid }}-help-panel" class="ui-infor-dialog__help" hidden>
                        <p id="{{ $uid }}-help" class="tw:m-0">{{ __('exports.advanced.help') }}</p>
                        <p id="{{ $uid }}-keyboard" class="tw:m-0">{{ __('exports.advanced.keyboard_hint') }}</p>
                        <p class="tw:m-0">{{ __('exports.advanced.preset_columns_help') }}</p>
                    </div>

                    {{-- Outside the tab panels: a message must be visible and focusable whichever tab is open. --}}
                    <p data-export-error hidden role="alert" tabindex="-1" class="ui-export-message tw:bg-error-container tw:text-error-container-foreground"></p>
                    @if($resolvedGridSource)
                        <p data-export-grid-warning hidden role="status" class="ui-export-message tw:bg-warning-container tw:text-warning-container-foreground"></p>
                    @endif

                    <div class="ui-export-tabs">
                        <x-ui.tab-list
                            :label="__('exports.advanced.tabs_label')"
                            :tabs="[
                                ['id' => $uid.'-options', 'label' => __('exports.advanced.tab_options')],
                                ['id' => $uid.'-presets', 'label' => __('exports.advanced.presets_title')],
                            ]"
                        />
                    </div>

                    <div class="modal-body ui-export-designer__body">
                        <div id="{{ $uid }}-options" role="tabpanel" aria-labelledby="{{ $uid }}-options-tab" tabindex="0" class="ui-export-panel active">
                            <div class="ui-export-section" role="group" aria-labelledby="{{ $uid }}-filters-title">
                                <h3 id="{{ $uid }}-filters-title" class="ui-infor-dialog__section-title">{{ __('exports.advanced.filters_title') }}</h3>
                                <div class="ui-export-fields">
                                @if(collect($fields)->contains('type','month'))
                                    <x-ui.date-range-picker class="ui-export-field ui-export-field--wide" label-class="ui-infor-dialog__label" :id="$uid.'-months'" granularity="month" start-name="date_from" :start-id="$uid.'-date_from'" :start-label="__('exports.advanced.filters.date_from')" end-name="date_to" :end-id="$uid.'-date_to'" :end-label="__('exports.advanced.filters.date_to')" :error-id="$uid.'-months-error'" />
                                @endif
                                @foreach($fields as $field)
                                    @continue($field['type'] === 'month')
                                    @php($fieldId = $uid.'-'.$field['name'])
                                    @if($field['type'] === 'date')
                                        <x-ui.date-picker size="sm" class="ui-export-field" label-class="ui-infor-dialog__label" :name="$field['name']" :id="$fieldId" :label="__($field['label'] ?? 'exports.advanced.filters.'.$field['name'])" :data-filter-name="$field['name']" />
                                    @elseif($field['type'] === 'supplier')
                                        <x-ui.searchable-select
                                            size="sm"
                                            class="ui-export-field"
                                            label-class="ui-infor-dialog__label"
                                            :id="$fieldId"
                                            :name="$field['name']"
                                            :label="__('exports.advanced.filters.'.$field['name'])"
                                            :placeholder="__('exports.advanced.all')"
                                            :data-filter-name="$field['name']"
                                            :show-sublabel-on-trigger="false"
                                            :options="collect($suppliers)->map(function ($supplier) {
                                                if (is_array($supplier)) {
                                                    return array_filter([
                                                        'value' => (string) ($supplier['value'] ?? ''),
                                                        'label' => (string) ($supplier['label'] ?? ''),
                                                        'sublabel' => $supplier['sublabel'] ?? null,
                                                    ], static fn ($v) => $v !== null);
                                                }

                                                return [
                                                    'value' => (string) $supplier->getRouteKey(),
                                                    'label' => ($supplier->relationLoaded('supplier') && trim((string) $supplier->supplier?->company_name) !== '' ? trim((string) $supplier->supplier->company_name) : (string) $supplier->name),
                                                ];
                                            })->values()->all()"
                                        />
                                    @elseif($field['type'] === 'period' && $periodZoom)
                                        <div class="ui-export-field">
                                            <label for="{{ $fieldId }}" class="ui-infor-dialog__label">{{ __('exports.advanced.filters.'.$field['name']) }}</label>
                                            <x-ui.browse-field
                                                entity="periods"
                                                :name="$field['name']"
                                                :id="$fieldId"
                                                :placeholder="__('exports.advanced.all')"
                                                :value-attributes="['data-filter-name' => $field['name']]"
                                                :data-lookup-labels="collect($periods)->mapWithKeys(fn ($period) => [(string) $period->id => (string) $period->display_label])->toJson()"
                                            />
                                        </div>
                                    @elseif($field['type'] === 'period')
                                        <x-ui.searchable-select
                                            size="sm"
                                            class="ui-export-field"
                                            label-class="ui-infor-dialog__label"
                                            :id="$fieldId"
                                            :name="$field['name']"
                                            :label="__('exports.advanced.filters.'.$field['name'])"
                                            :placeholder="__('exports.advanced.all')"
                                            :data-filter-name="$field['name']"
                                            :show-sublabel-on-trigger="false"
                                            :options="collect($periods)->map(fn ($period) => ['value' => (string) $period->id, 'label' => (string) $period->display_label])->values()->all()"
                                        />
                                    @elseif($field['type'] === 'multi-select')
                                        @php($multiOptions = $filterOptions[$field['name']] ?? ($field['name'] === 'materials' ? $materials : []))
                                        @php($multiUnit = isset($field['unit_label']) ? __($field['unit_label']) : __('exports.advanced.filters.'.$field['name']))
                                        <x-ui.multi-select
                                            size="sm"
                                            class="ui-export-field"
                                            label-class="ui-infor-dialog__label"
                                            :id="$fieldId"
                                            :name="$field['name'].'[]'"
                                            :label="__('exports.advanced.filters.'.$field['name'])"
                                            :placeholder="__('exports.advanced.all')"
                                            :search-placeholder="__('exports.advanced.filters.'.$field['name']).'...'"
                                            :item-unit-label="$multiUnit"
                                            :data-filter-name="$field['name']"
                                            :options="$multiOptions"
                                        />
                                    @elseif(in_array($field['name'], ['search', 'q'], true))
                                        @php($placeholder = isset($field['placeholder']) ? __($field['placeholder']) : __('exports.advanced.all'))
                                        @php($hint = isset($field['hint']) ? __($field['hint']) : null)
                                        @if($documentZoom)
                                        <div class="ui-export-field">
                                            <label for="{{ $fieldId }}" class="ui-infor-dialog__label">{{ __('exports.advanced.filters.'.$field['name']) }}</label>
                                            <x-ui.browse-field
                                                entity="export_documents"
                                                mode="text"
                                                :name="$field['name']"
                                                :id="$fieldId"
                                                :title="\App\Support\Export\ExportDocumentLookup::title($definition)"
                                                :placeholder="$placeholder"
                                                :maxlength="255"
                                                :aria-describedby="$hint ? $fieldId.'-hint' : null"
                                                :lookup-url="\App\Support\PortalPath::routePath('exports.document-lookup', ['export_key' => $exportKey])"
                                                :value-attributes="['data-filter-name' => $field['name']]"
                                                :data-lookup-params-from="json_encode($documentZoomParams)"
                                            />
                                            @if($hint)
                                                <span id="{{ $fieldId }}-hint" class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ $hint }}</span>
                                            @endif
                                        </div>
                                        @else
                                        <x-ui.searchable-select
                                            size="sm"
                                            class="ui-export-field"
                                            label-class="ui-infor-dialog__label"
                                            :id="$fieldId"
                                            :name="$field['name']"
                                            :label="__('exports.advanced.filters.'.$field['name'])"
                                            :placeholder="$placeholder"
                                            :search-placeholder="$placeholder"
                                            :helper="$hint"
                                            :helper-id="$hint ? $fieldId.'-hint' : null"
                                            :data-filter-name="$field['name']"
                                            :allow-custom="true"
                                            :remote="true"
                                            :preload-on-open="true"
                                            :export-filter-context="true"
                                            :show-sublabel-on-trigger="false"
                                            :maxlength="255"
                                            :suggestions-url="route('exports.search-suggestions', ['export_key' => $exportKey])"
                                        />
                                        @endif
                                    @else
                                        <div class="ui-export-field">
                                            <label for="{{ $fieldId }}" class="ui-infor-dialog__label">{{ __('exports.advanced.filters.'.$field['name']) }}</label>
                                            @if($field['type'] === 'select')
                                                <select id="{{ $fieldId }}" name="{{ $field['name'] }}" data-filter-name="{{ $field['name'] }}" class="ui-select ui-select--sm">
                                                    @if(!($field['required'] ?? false))<option value="">{{ __('exports.advanced.all') }}</option>@endif
                                                    @foreach($field['options'] as $value)<option value="{{ $value }}">{{ isset($field['labels'][$value]) ? __($field['labels'][$value]) : (($field['domain'] ?? 'po') === 'local_invoice' ? \App\Support\StatusHelper::localInvoiceLabel($value) : (($field['domain'] ?? 'po') === 'currency' ? $value : ($value === 'unresponded' ? __('exports.advanced.unresponded') : __('status.'.($field['domain'] ?? 'po').'.'.$value)))) }}</option>@endforeach
                                                </select>
                                            @else
                                                @if($field['type'] === 'boolean')
                                                    <select id="{{ $fieldId }}" name="{{ $field['name'] }}" data-filter-name="{{ $field['name'] }}" class="ui-select ui-select--sm"><option value="">{{ __('exports.advanced.all') }}</option><option value="1">{{ __('exports.advanced.enabled') }}</option><option value="0">{{ __('exports.advanced.disabled') }}</option></select>
                                                @else
                                                    @php($placeholder = isset($field['placeholder']) ? __($field['placeholder']) : null)
                                                    @php($hint = isset($field['hint']) ? __($field['hint']) : null)
                                                    <input
                                                        type="{{ $field['type'] === 'number' ? 'number' : 'text' }}"
                                                        id="{{ $fieldId }}"
                                                        name="{{ $field['name'] }}"
                                                        data-filter-name="{{ $field['name'] }}"
                                                        class="ui-input ui-input--sm"
                                                        maxlength="255"
                                                        @if($field['type'] === 'number') step="any" min="0" @endif
                                                        @if($placeholder) placeholder="{{ $placeholder }}" @endif
                                                        @if($hint) aria-describedby="{{ $fieldId }}-hint" @endif
                                                    >
                                                    @if($hint)
                                                        <span id="{{ $fieldId }}-hint" class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ $hint }}</span>
                                                    @endif
                                                @endif
                                            @endif
                                        </div>
                                    @endif
                                    @if($field['name'] === 'end_date' && $hasStartDate)
                                        <div class="ui-export-field ui-export-field--wide">
                                            <div class="ui-export-relative">
                                                <label class="ui-export-check"><input type="checkbox" data-export-relative aria-controls="{{ $uid }}-relative-panel" aria-expanded="false">{{ __('exports.advanced.relative') }}</label>
                                                <div id="{{ $uid }}-relative-panel" data-export-relative-panel hidden class="ui-export-relative-panel">
                                                    <div class="ui-export-relative-panel__controls">
                                                        <label for="{{ $uid }}-days" class="tw:m-0 tw:text-ui-sm">{{ __('exports.advanced.days') }}</label>
                                                        <input id="{{ $uid }}-days" type="number" min="1" max="3650" value="30" data-export-days aria-describedby="{{ $uid }}-relative-hint" class="ui-input ui-input--sm ui-tabular-nums tw:w-24" disabled>
                                                        <div class="ui-export-relative-panel__presets" role="group" aria-label="{{ __('exports.advanced.days') }}">
                                                            @foreach([7, 30, 90] as $presetDays)
                                                                <button type="button" class="ui-export-days-chip ui-focus-ring" data-export-days-preset="{{ $presetDays }}" aria-pressed="{{ $presetDays === 30 ? 'true' : 'false' }}" disabled>{{ __('exports.advanced.relative_preset_days', ['days' => $presetDays]) }}</button>
                                                            @endforeach
                                                        </div>
                                                    </div>
                                                    <p id="{{ $uid }}-relative-hint" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('exports.advanced.relative_hint') }}</p>
                                                </div>
                                            </div>
                                        </div>
                                    @endif
                                @endforeach
                                </div>
                            </div>

                            <div class="ui-export-section">
                                <h3 id="{{ $uid }}-columns-title" class="ui-infor-dialog__section-title">{{ __('exports.advanced.columns_title') }}</h3>
                                <fieldset data-column-designer class="ui-column-designer" aria-labelledby="{{ $uid }}-columns-title" disabled>
                                    <div class="ui-column-ribbon">
                                        <div class="ui-column-ribbon__group" role="group" aria-label="{{ __('exports.advanced.column_actions') }}">
                                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-column-command="hide"><x-ui.icon name="eye-off" size="xs" aria-hidden="true" /><span class="ui-ag-command__label">{{ __('exports.advanced.hide') }}</span></button>
                                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-column-command="unhide" aria-expanded="false" aria-controls="{{ $uid }}-unhide"><x-ui.icon name="eye" size="xs" aria-hidden="true" /><span class="ui-ag-command__label">{{ __('exports.advanced.unhide') }}</span></button>
                                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-column-command="move-left"><x-ui.icon name="arrow-left" size="xs" aria-hidden="true" /><span class="ui-ag-command__label">{{ __('exports.advanced.left') }}</span></button>
                                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-column-command="move-right"><x-ui.icon name="arrow-right" size="xs" aria-hidden="true" /><span class="ui-ag-command__label">{{ __('exports.advanced.right') }}</span></button>
                                            <button type="button" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" data-column-command="menu" aria-haspopup="menu" aria-expanded="false" aria-controls="{{ $uid }}-column-menu" aria-label="{{ __('exports.advanced.column_menu') }}" data-ui-tooltip="{{ __('exports.advanced.column_menu') }}"><x-ui.icon name="ellipsis" size="sm" aria-hidden="true" /></button>
                                        </div>
                                        <div class="ui-column-ribbon__group" role="group" aria-labelledby="{{ $uid }}-column-set">
                                            <span id="{{ $uid }}-column-set" class="ui-column-ribbon__label">{{ __('exports.advanced.column_set') }}:</span>
                                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-column-command="reset" data-export-reset><span class="ui-ag-command__label">{{ __('exports.advanced.quick_default') }}</span></button>
                                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-column-command="select-all"><span class="ui-ag-command__label">{{ __('exports.advanced.quick_all') }}</span></button>
                                            <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-column-command="minimal"><span class="ui-ag-command__label">{{ __('exports.advanced.quick_minimal') }}</span></button>
                                        </div>
                                        <div class="ui-column-search-bar">
                                            <span data-column-search-status class="tw:text-ui-xs tw:text-on-surface-variant" aria-live="polite"></span>
                                            <label for="{{ $uid }}-column-search" class="tw:sr-only">{{ __('exports.advanced.search_columns_label') }}</label>
                                            <input id="{{ $uid }}-column-search" type="search" data-column-search class="ui-input ui-input--sm" placeholder="{{ __('exports.advanced.search_columns_placeholder') }}" autocomplete="off">
                                        </div>
                                    </div>
                                    <div data-column-search-hidden class="ui-column-search-hidden" hidden></div>
                                    <div data-column-scroll class="ui-column-scroll">
                                        <div class="ui-column-sheet">
                                            <div id="{{ $uid }}-columns" data-export-columns class="ui-column-sheet__headers" role="listbox" aria-orientation="horizontal" aria-label="{{ __('exports.advanced.select_column') }}" aria-describedby="{{ $uid }}-keyboard"></div>
                                            <div data-column-empty-rows aria-hidden="true"></div>
                                        </div>
                                    </div>
                                    <div class="ui-column-summary"><span data-column-selected-label></span><span data-column-summary class="ui-tabular-nums"></span></div>
                                    <p data-column-feedback class="tw:sr-only" aria-live="polite" aria-atomic="true"></p>
                                </fieldset>
                            </div>

                            <div data-export-format-section class="ui-export-section" role="group" aria-labelledby="{{ $uid }}-output-title">
                                <h3 id="{{ $uid }}-output-title" class="ui-infor-dialog__section-title">{{ __('exports.advanced.output_title') }}</h3>
                                <div class="ui-export-fields">
                                    <div class="ui-export-field">
                                        <label for="{{ $uid }}-format" class="ui-infor-dialog__label">{{ __('exports.advanced.format_title') }}</label>
                                        <select id="{{ $uid }}-format" data-export-format class="ui-select ui-select--sm" aria-describedby="{{ $uid }}-format-hint"><option value="xlsx">XLSX</option><option value="csv">CSV</option></select>
                                    </div>
                                    <div data-export-csv-delimiter-group class="ui-export-field" hidden>
                                        <label for="{{ $uid }}-csv-delimiter" class="ui-infor-dialog__label">{{ __('exports.advanced.csv_delimiter_title') }}</label>
                                        <select id="{{ $uid }}-csv-delimiter" data-export-csv-delimiter class="ui-select ui-select--sm">
                                            <option value="," @selected(app()->getLocale() !== 'id')>{{ __('exports.advanced.csv_delimiter_comma') }}</option>
                                            <option value=";" @selected(app()->getLocale() === 'id')>{{ __('exports.advanced.csv_delimiter_semicolon') }}</option>
                                        </select>
                                    </div>
                                    <div class="ui-export-field ui-export-field--wide">
                                        <p id="{{ $uid }}-format-hint" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('exports.advanced.csv_hint') }}</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div id="{{ $uid }}-presets" role="tabpanel" aria-labelledby="{{ $uid }}-presets-tab" tabindex="0" class="ui-export-panel" data-export-presets-section hidden>
                            <div class="ui-column-ribbon" role="toolbar" aria-label="{{ __('exports.advanced.preset_commands_label') }}">
                                <div class="ui-column-ribbon__group">
                                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-export-save><x-ui.icon name="save" size="xs" aria-hidden="true" /><span class="ui-ag-command__label">{{ __('exports.advanced.save') }}</span></button>
                                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-export-update><x-ui.icon name="pencil" size="xs" aria-hidden="true" /><span class="ui-ag-command__label">{{ __('exports.advanced.update') }}</span></button>
                                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-export-duplicate hidden><x-ui.icon name="copy" size="xs" aria-hidden="true" /><span class="ui-ag-command__label">{{ __('exports.advanced.duplicate_to_personal') }}</span></button>
                                </div>
                                <div class="ui-column-ribbon__group">
                                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-export-delete><x-ui.icon name="trash-2" size="xs" aria-hidden="true" /><span class="ui-ag-command__label">{{ __('exports.advanced.delete') }}</span></button>
                                </div>
                            </div>
                            <p data-export-team-readonly hidden class="tw:m-0 tw:text-ui-sm tw:text-on-surface">{{ __('exports.advanced.team_readonly_hint') }}</p>
                            <div class="ui-export-fields ui-export-fields--single">
                                <div class="ui-export-field">
                                    <label for="{{ $uid }}-name" class="ui-infor-dialog__label">{{ __('exports.advanced.preset_name') }}</label>
                                    <input id="{{ $uid }}-name" data-export-preset-name type="text" maxlength="80" autocomplete="off" class="ui-input ui-input--sm">
                                </div>
                                <div data-export-preset-scope-group class="ui-export-field" hidden>
                                    <label for="{{ $uid }}-scope" class="ui-infor-dialog__label">{{ __('exports.advanced.preset_scope') }}</label>
                                    <select id="{{ $uid }}-scope" data-export-preset-scope class="ui-select ui-select--sm">
                                        <option value="personal">{{ __('exports.advanced.scope_personal') }}</option>
                                        <option value="team">{{ __('exports.advanced.scope_team') }}</option>
                                    </select>
                                </div>
                                <div class="ui-export-field">
                                    <label class="ui-export-check"><input type="checkbox" data-export-default>{{ __('exports.advanced.make_default') }}</label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="ui-infor-dialog__statusbar">
                        <div data-export-preview class="ui-export-preview tw:mr-auto tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" role="status" aria-live="polite"></div>
                        <p data-export-status aria-live="polite" class="tw:m-0"></p>
                    </div>
                </div>
            </form>
        </div>
        <div id="{{ $uid }}-column-menu" data-column-menu data-column-layer class="ui-column-layer ui-column-menu" role="menu" aria-label="{{ __('exports.advanced.column_menu') }}" hidden>
            <button type="button" role="menuitem" data-column-command="hide">{{ __('exports.advanced.hide') }}</button>
            <button type="button" role="menuitem" data-column-command="unhide">{{ __('exports.advanced.unhide') }}</button>
            <button type="button" role="menuitem" data-column-command="move-left">{{ __('exports.advanced.left') }}</button>
            <button type="button" role="menuitem" data-column-command="move-right">{{ __('exports.advanced.right') }}</button>
            <button type="button" role="menuitem" data-column-command="reset">{{ __('exports.advanced.reset') }}</button>
        </div>
        <div id="{{ $uid }}-unhide" data-column-unhide data-column-layer class="ui-column-layer ui-column-unhide" role="group" aria-labelledby="{{ $uid }}-unhide-label" hidden>
            <label id="{{ $uid }}-unhide-label" for="{{ $uid }}-hidden-select">{{ __('exports.advanced.unhide') }}</label>
            <select id="{{ $uid }}-hidden-select" data-column-hidden-select class="ui-select ui-select--sm" aria-describedby="{{ $uid }}-restore-position"></select>
            <p id="{{ $uid }}-restore-position" data-column-restore-position class="ui-column-help"></p>
            <div class="tw:flex tw:flex-wrap tw:gap-2">
                <x-ui.button type="button" size="sm" data-column-command="restore">{{ __('exports.advanced.restore') }}</x-ui.button>
                <x-ui.button type="button" size="sm" variant="ghost" data-column-command="close-layer">{{ __('common.actions.cancel') }}</x-ui.button>
            </div>
        </div>
    </dialog>
    <template data-export-column-template>
        <div data-export-column draggable="true" class="ui-column-header" role="option" tabindex="-1" aria-selected="false">
            <span data-column-letter class="ui-column-header__letter" aria-hidden="true"></span>
            <span data-column-label class="ui-column-header__label"></span>
            <span data-column-required class="ui-column-header__required" hidden>{{ __('exports.advanced.required') }}</span>
        </div>
    </template>
</div>
