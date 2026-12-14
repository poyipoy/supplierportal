@php
    $dialogId = 'uploadGrBulkModal';
    $helpId = $dialogId.'Help';
@endphp

<dialog class="ui-native-dialog ui-infor-dialog" id="{{ $dialogId }}" aria-labelledby="uploadGrBulkModalLabel" closedby="any">
    <div class="modal-dialog modal-dialog-scrollable modal-dialog-centered">
        <form method="POST" action="{{ route($routePrefix.'.upload-gr') }}" enctype="multipart/form-data" id="uploadGrBulkForm" data-async-submit data-async-summary-skip-file-errors="true">
            @csrf
            <div class="modal-content">
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="uploadGrBulkModalLabel">
                        {{ __('local_procurement.gr_documents.title') }}
                    </h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>

                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('local_procurement.documents.commands_label') }}">
                    <div class="ui-infor-dialog__commands-group">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring" id="btnSubmitGrUpload">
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
                            aria-controls="{{ $helpId }}"
                            data-ui-tooltip="{{ __('table.toolbar.help') }}"
                            data-infor-help-toggle
                        >
                            <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                <p id="{{ $helpId }}" class="ui-infor-dialog__help" hidden>{{ __('local_procurement.gr_documents.help') }}</p>

                <div class="modal-body tw:space-y-4">
                    <div class="ui-infor-dialog__fields">
                        <label id="grUploadPurchaseOrder-label" for="grUploadPurchaseOrder" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                            {{ __('local_procurement.gr_documents.po_label') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <x-ui.browse-field
                                entity="local_pos"
                                name="purchase_order"
                                id="grUploadPurchaseOrder"
                                mode="select"
                                context="local"
                                value-key="hash"
                                :placeholder="__('local_procurement.gr_documents.po_placeholder')"
                                :required="true"
                                aria-describedby="grUploadPurchaseOrder-helper"
                                :input-class="$errors->has('purchase_order') ? 'is-invalid' : ''"
                            />
                            <p id="grUploadPurchaseOrder-helper" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">
                                {{ __('local_procurement.gr_documents.po_help') }}
                            </p>
                            @error('purchase_order')
                                <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                            @enderror
                        </div>

                        <label for="grDocumentFile" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                            {{ __('local_procurement.gr_documents.file') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <x-ui.file-upload
                                variant="infor"
                                name="file"
                                id="grDocumentFile"
                                :label="__('local_procurement.gr_documents.file')"
                                :helper="__('local_procurement.gr_documents.formats')"
                                accept=".pdf,.zip"
                                :max-size-mb="config('native_file_security.zip.max_upload_bytes') / 1024 / 1024"
                                required
                            />
                        </div>
                    </div>

                    <div class="ui-infor-dialog__section">
                        <h3 class="ui-infor-dialog__section-title tw:flex tw:items-center tw:gap-1.5">
                            <x-ui.icon name="info" size="xs" class="tw:text-on-surface-variant" aria-hidden="true" />
                            <span>{{ __('local_procurement.surface.naming') }}</span>
                        </h3>
                        <ul class="tw:m-0 tw:list-disc tw:ps-4 tw:space-y-0.5 tw:text-ui-xs tw:text-on-surface-variant tw:leading-relaxed">
                            <li>{{ __('local_procurement.gr_documents.pdf_name') }}</li>
                            <li>{{ __('local_procurement.gr_documents.zip_rule') }}</li>
                        </ul>
                    </div>
                </div>

                <div class="ui-infor-dialog__statusbar">
                    <span>{{ __('local_procurement.gr_documents.file') }}</span>
                    <span>PDF / ZIP</span>
                </div>
            </div>
        </form>
    </div>
</dialog>
