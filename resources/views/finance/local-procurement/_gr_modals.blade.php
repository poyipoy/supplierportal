<dialog id="editPoGrModal" class="ui-native-dialog ui-infor-dialog local-po-gr-modal" aria-labelledby="editPoGrTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" data-gr-edit-form class="modal-content">
            @csrf @method('PUT')
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="editPoGrTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">
                    {{ __('local_procurement.gr_table.edit_title') }} <span class="ui-tabular-nums" data-gr-modal-number></span>
                </h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-ag-command__label tw:font-bold">{{ __('local_invoice.actions.save_changes') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                    </button>
                </div>
            </div>

            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="editPoGrNumber" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('local_procurement.surface.gr_number') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input id="editPoGrNumber" name="gr_number" maxlength="100" class="ui-input ui-input--sm ui-tabular-nums" required></div>

                    <label for="editPoGrDate" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('local_procurement.labels.gr_date') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><x-ui.date-picker id="editPoGrDate" name="gr_date" required="true" size="sm" /></div>

                    <label for="editPoGrQty" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('common.fields.qty') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control"><input id="editPoGrQty" name="qty" type="number" step="0.001" min="0.001" class="ui-input ui-input--sm ui-tabular-nums" required></div>

                    <label for="editPoGrUom" class="ui-infor-dialog__label ui-infor-dialog__label--required">{{ __('local_procurement.labels.uom') }} <span class="tw:text-error" aria-hidden="true">*</span>:</label>
                    <div class="ui-infor-dialog__control">
                        <select id="editPoGrUom" name="uom" class="ui-select ui-select--sm" required>
                            <option value="">{{ __('local_procurement.labels.choose_uom') }}</option>
                            @foreach(\App\Models\LocalGoodsReceipt::UOMS as $uom)<option value="{{ $uom }}">{{ $uom }}</option>@endforeach
                        </select>
                    </div>

                    <label for="editPoGrDescription" class="ui-infor-dialog__label">{{ __('local_procurement.labels.goods_description') }}:</label>
                    <div class="ui-infor-dialog__control"><textarea id="editPoGrDescription" name="description" maxlength="2000" class="ui-textarea" rows="2"></textarea></div>

                    <label for="editPoGrNotes" class="ui-infor-dialog__label">{{ __('local_invoice.labels.optional_notes') }}:</label>
                    <div class="ui-infor-dialog__control"><textarea id="editPoGrNotes" name="notes" maxlength="2000" class="ui-textarea" rows="2"></textarea></div>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('local_procurement.gr_table.edit_title') }}</span>
                <span data-gr-modal-number class="ui-tabular-nums"></span>
            </div>
        </form>
    </div>
</dialog>

<dialog id="cancelPoGrModal" class="ui-native-dialog ui-infor-dialog local-po-gr-modal" aria-labelledby="cancelPoGrTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" data-gr-cancel-form class="modal-content">
            @csrf
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="cancelPoGrTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('local_procurement.actions.cancel_gr') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="x-circle" size="xs" class="tw:text-error" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold tw:text-error">{{ __('local_procurement.surface.cancel_gr_yes') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                    </button>
                </div>
            </div>

            <div class="modal-body tw:space-y-3">
                <p class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface ui-tabular-nums" data-gr-modal-number></p>
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_procurement.surface.cancel_gr_help') }}</p>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('local_procurement.actions.cancel_gr') }}</span>
                <span data-gr-modal-number class="ui-tabular-nums"></span>
            </div>
        </form>
    </div>
</dialog>

<dialog id="uploadGrDocumentModal" class="ui-native-dialog ui-infor-dialog local-po-gr-modal" aria-labelledby="uploadGrDocumentTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" enctype="multipart/form-data" data-gr-document-form data-async-submit data-async-summary-skip-file-errors="true" class="modal-content">
            @csrf
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="uploadGrDocumentTitle" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">
                    {{ __('local_procurement.gr_documents.row_title') }} <span class="ui-tabular-nums" data-gr-modal-number></span>
                </h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('local_procurement.documents.commands_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="upload" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('local_invoice.form.document_upload') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('local_invoice.actions.cancel') }}</span>
                    </button>
                </div>
                <div class="ui-infor-dialog__commands-group">
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.help') }}"
                        aria-expanded="false"
                        aria-controls="uploadGrDocumentModalHelp"
                        data-ui-tooltip="{{ __('table.toolbar.help') }}"
                        data-infor-help-toggle
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                </div>
            </div>

            <p id="uploadGrDocumentModalHelp" class="ui-infor-dialog__help" hidden>{{ __('local_procurement.gr_documents.row_help') }}</p>

            <div class="modal-body tw:space-y-4">
                <div class="ui-infor-dialog__fields">
                    <label for="grRowDocumentFile" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                        {{ __('local_procurement.gr_documents.row_file') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                    </label>
                    <div class="ui-infor-dialog__control">
                        <x-ui.file-upload
                            variant="infor"
                            name="file"
                            id="grRowDocumentFile"
                            accept=".pdf"
                            :label="__('local_procurement.gr_documents.row_file')"
                            :helper="__('local_procurement.gr_documents.optional_help')"
                            :max-size-mb="5"
                            required
                        />
                    </div>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('local_procurement.gr_documents.row_file') }}</span>
                <span>PDF (5 MB)</span>
            </div>
        </form>
    </div>
</dialog>
