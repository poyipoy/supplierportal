@php
    $dialogId = 'localGrImportModal';
    $helpId = $dialogId.'Help';
    $importTabId = $dialogId.'TabImport';
    $guideTabId = $dialogId.'TabGuide';
@endphp

<dialog id="{{ $dialogId }}" class="ui-native-dialog ui-infor-dialog ui-infor-dialog--xl local-import-modal" aria-labelledby="localGrImportModalLabel" closedby="any">
    <div class="modal-dialog modal-xl modal-dialog-scrollable modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="localGrImportModalLabel">
                    {{ __('local_procurement.import.gr_title') }}
                </h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('local_procurement.import.commands_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" id="btnParseLocalGrImport">
                        <span class="ui-spinner tw:hidden" id="localGrImportSpinner" aria-hidden="true"></span>
                        <span class="ui-ag-command__label tw:font-bold">{{ __('local_procurement.large_import.check_file') }}</span>
                    </button>

                    <form id="localGrImportConfirmForm" method="POST" action="{{ route($routePrefix.'.import.gr.confirm') }}" class="tw:contents" data-managed-submit>
                        @csrf
                        <input type="hidden" name="token" id="localGrImportToken" value="">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring" id="btnConfirmLocalGrImport" disabled hidden>
                            <span class="ui-ag-command__label tw:font-bold">{{ __('local_procurement.large_import.save_gr') }}</span>
                        </button>
                    </form>

                    <button type="button" class="ui-ag-command local-import-recheck ui-motion ui-focus-ring" id="btnRevalidateLocalGrImport" hidden>
                        <x-ui.icon name="refresh-cw" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __('local_procurement.large_import.revalidate') }}</span>
                    </button>

                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" id="btnReplaceLocalGrImport" hidden>
                        <x-ui.icon name="file-up" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __('local_procurement.large_import.replace') }}</span>
                    </button>

                    <span class="tw:contents" data-import-reload-host></span>

                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('local_invoice.actions.close') }}</span>
                    </button>
                </div>

                <div class="ui-infor-dialog__commands-group">
                    <a href="{{ route($routePrefix.'.import.gr.template') }}" download class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="download" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __('local_procurement.import.template') }}</span>
                    </a>
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.help') }}"
                        aria-expanded="false"
                        aria-controls="{{ $helpId }}"
                        data-ui-tooltip="{{ __('table.toolbar.help') }}"
                        data-infor-help-toggle
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <p id="{{ $helpId }}" class="ui-infor-dialog__help" hidden>{{ __('local_procurement.import.gr_help') }}</p>

            <div class="ui-infor-dialog__workflow">
                @include('finance.local-procurement._import_workflow')
            </div>

            <div class="modal-body tw:space-y-3">
                <x-ui.tab-list
                    :label="__('local_procurement.import.tabs_label')"
                    :active="$importTabId"
                    :tabs="[
                        ['id' => $importTabId, 'label' => __('local_procurement.import.tab_import')],
                        ['id' => $guideTabId, 'label' => __('local_procurement.import.tab_guide')],
                    ]"
                />

                <div id="{{ $importTabId }}" role="tabpanel" aria-labelledby="{{ $importTabId }}-tab" tabindex="0" class="active tw:space-y-3">
                    @include('finance.local-procurement._import_recovery', ['importName' => 'Gr'])

                    <div class="ui-infor-dialog__fields" data-import-file-picker>
                        <label for="localGrImportFile" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                            {{ __('local_procurement.import.gr_file') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <x-ui.file-upload
                                variant="infor"
                                name="import_file"
                                id="localGrImportFile"
                                :label="__('local_procurement.import.gr_file')"
                                :helper="__('local_procurement.import.gr_format')"
                                :max-size-mb="intdiv(config('local_procurement_imports.max_file_kib'), 1024)"
                                :max-size-mb-by-extension="['csv' => intdiv(config('local_procurement_imports.max_csv_file_kib'), 1024)]"
                                accept=".xlsx,.csv,.xls"
                            />
                        </div>
                    </div>

                    <div data-import-status-host class="tw:empty:hidden"></div>
                    <div data-import-warnings-host class="tw:empty:hidden"></div>

                    {{-- Panel Hasil Validasi / Preview --}}
                    <div id="localGrImportResult" class="tw:hidden tw:space-y-3">
                        @include('finance.local-procurement._import_review_banner', ['importName' => 'Gr'])

                        {{-- Panel Messages gaya Infor LN: heading + hitungan error, daftar datar tanpa latar berwarna. --}}
                        <section id="localGrImportErrorsPanel" class="local-import-messages tw:hidden" aria-labelledby="localGrImportErrorsTitle">
                            <h3 class="local-import-messages__title">
                                <span id="localGrImportErrorsTitle">{{ __('local_procurement.import.gr_error') }}</span>
                                <span class="local-import-messages__count">
                                    <x-ui.icon name="circle-x" size="sm" aria-hidden="true" />
                                    <span id="localGrImportErrorsCount" class="ui-tabular-nums">0</span>
                                </span>
                            </h3>
                            <p class="local-import-messages__help">{{ __('local_procurement.import.errors_help') }}</p>
                            <div id="localGrImportErrorsSummaryPanel" class="local-import-messages__summary tw:hidden">
                                <h4 class="local-import-messages__subtitle">{{ __('local_procurement.large_import.errors_by_type') }}</h4>
                                <ul id="localGrImportErrorsSummary" class="local-import-messages__types" role="list"></ul>
                            </div>
                            <div id="localGrImportErrorsToolbar" class="local-import-messages__toolbar">
                                <a id="localGrImportErrorsDownload" href="#" download class="ui-ag-command ui-motion ui-focus-ring tw:ms-auto">
                                    <x-ui.icon name="download" size="xs" aria-hidden="true" />
                                    <span class="ui-ag-command__label">{{ __('local_procurement.large_import.errors_download') }}</span>
                                </a>
                            </div>
                            <div id="localGrImportErrorsGrid" class="local-import-messages__grid ui-table-responsive">
                                <table class="ui-table ui-table--sm ui-table--striped tw:mb-0 tw:text-ui-xs">
                                    <caption class="tw:sr-only">{{ __('local_procurement.import.gr_error') }}</caption>
                                    <thead>
                                        <tr>
                                            <th scope="col" class="tw:text-end" style="width: 4.5rem;">{{ __('local_procurement.import.row') }}</th>
                                            <th scope="col" style="width: 10rem;">{{ __('local_procurement.large_import.error_column') }}</th>
                                            <th scope="col">{{ __('local_procurement.large_import.error_message') }}</th>
                                            <th scope="col" style="width: 14rem;">{{ __('local_procurement.large_import.error_reference') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody id="localGrImportErrorsList"></tbody>
                                </table>
                            </div>
                        </section>

                        {{-- KPI Summary Strip --}}
                        <div data-import-metrics class="local-import-preview-metrics tw:grid tw:grid-cols-2 tw:sm:grid-cols-6 tw:gap-1 tw:border tw:border-outline-variant tw:rounded-ui-sm tw:p-2">
                            <div class="tw:min-w-0 tw:py-1 tw:px-2">
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:font-semibold">{{ __('local_procurement.import.source_rows') }}</div>
                                <div class="tw:text-ui-sm tw:tabular-nums tw:font-bold tw:text-on-surface" id="kpiGrSourceRows">0</div>
                            </div>
                            <div class="tw:min-w-0 tw:py-1 tw:px-2">
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:font-semibold">{{ __('local_procurement.labels.gr_consolidated') }}</div>
                                <div class="tw:text-ui-sm tw:tabular-nums tw:font-bold tw:text-primary" id="kpiGrConsolidated">0</div>
                            </div>
                            <div class="tw:min-w-0 tw:py-1 tw:px-2">
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:font-semibold">{{ __('local_procurement.labels.gr_new') }}</div>
                                <div class="tw:text-ui-sm tw:tabular-nums tw:font-bold tw:text-success" id="kpiGrNew">0</div>
                            </div>
                            <div class="tw:min-w-0 tw:py-1 tw:px-2">
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:font-semibold">{{ __('local_procurement.labels.gr_existing') }}</div>
                                <div class="tw:text-ui-sm tw:tabular-nums tw:font-bold tw:text-on-surface" id="kpiGrExisting">0</div>
                            </div>
                            <div class="tw:min-w-0 tw:py-1 tw:px-2">
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:font-semibold">{{ __('finance.review.po_unmatched') }}</div>
                                <div class="tw:text-ui-sm tw:tabular-nums tw:font-bold tw:text-warning" id="kpiGrUnmatchedPo">0</div>
                            </div>
                            <div class="tw:min-w-0 tw:py-1 tw:px-2">
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:font-semibold">{{ __('local_procurement.import.error_rows') }}</div>
                                <div class="tw:text-ui-sm tw:tabular-nums tw:font-bold tw:text-error" id="kpiGrInvalidRows">0</div>
                            </div>
                        </div>

                        {{-- Tabel Pratinjau Parsed Data --}}
                        <div id="localGrImportPreviewPanel" class="tw:hidden tw:space-y-2">
                            <div class="tw:flex tw:items-center tw:justify-between">
                                <div class="tw:font-bold tw:text-on-surface tw:text-ui-sm">
                                    {{ __('finance.review.gr_preview') }}
                                </div>
                                <span class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" id="localGrImportRowCount"></span>
                            </div>
                            <div class="local-po-import-preview-scroll ui-table-responsive tw:border tw:border-outline-variant tw:rounded-ui-sm">
                                <table class="ui-table ui-table--sm ui-table--striped ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs">
                                    <thead class="tw:sticky tw:top-0">
                                        <tr>
                                            <th scope="col" style="width: 45px;" class="tw:text-center">{{ __('local_procurement.import.row') }}</th>
                                            <th scope="col">{{ __('finance.review.gr_number') }}</th>
                                            <th scope="col">{{ __('finance.review.related_po') }}</th>
                                            <th scope="col">{{ __('local_invoice.labels.description') }}</th>
                                            <th scope="col" class="tw:text-center">{{ __('local_procurement.labels.receipt_date') }}</th>
                                            <th scope="col" class="tw:text-end">{{ __('local_procurement.labels.gr_qty_pcs') }}</th>
                                            <th scope="col">{{ __('local_procurement.labels.uom') }}</th>
                                            <th scope="col" class="tw:text-center">{{ __('local_procurement.import.rows_short') }}</th>
                                            <th scope="col" class="tw:text-center">{{ __('finance.review.status_action') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody id="localGrImportPreviewBody"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div data-import-controls-host class="tw:empty:hidden"></div>
                </div>

                <div id="{{ $guideTabId }}" role="tabpanel" aria-labelledby="{{ $guideTabId }}-tab" tabindex="0" hidden class="tw:space-y-3">
                    <section class="local-import-guide">
                        <h3 class="ui-infor-dialog__section-title">{{ __('local_procurement.import.gr_template') }}</h3>
                        <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface">{{ __('finance.review.gr_mapping') }}</p>
                        <ul class="tw:m-0 tw:list-disc tw:ps-4 tw:space-y-1 tw:text-ui-xs tw:text-on-surface-variant tw:leading-relaxed">
                            <li>{{ __('finance.review.column_j_gr') }}</li>
                            <li>{{ __('finance.review.column_l') }}</li>
                            <li>{{ __('finance.review.column_p') }}</li>
                            <li>{{ __('finance.review.column_t') }}</li>
                            <li>{{ __('finance.review.aggregation', ['description' => __('local_procurement.import.combine_help')]) }}</li>
                            <li>{{ __('local_procurement.import.no_amount') }}</li>
                        </ul>
                    </section>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('local_procurement.import.format_limits') }}</span>
                <span class="ui-tabular-nums">{{ __('local_procurement.import.gr_template') }}</span>
            </div>
        </div>
    </div>
</dialog>

<div data-local-import="GR" data-import-preview="{{ route($routePrefix.'.import.gr.preview') }}" data-import-index="{{ route($routePrefix.'.imports.index') }}" data-modal-id="localGrImportModal" data-previous="{{ __('local_procurement.large_import.previous') }}" data-next="{{ __('local_procurement.large_import.next') }}" data-cancel="{{ __('local_procurement.large_import.cancel') }}" hidden></div>

@once
<script id="local-import-i18n" type="application/json">@json(\App\Support\JsTranslations::localImportPayload())</script>
@endonce
