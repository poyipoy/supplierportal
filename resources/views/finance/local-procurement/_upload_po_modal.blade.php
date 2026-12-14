@php
    $dialogId = 'uploadPoDocumentModal';
    $helpId = $dialogId.'Help';
    $uploadSupplierId = (string) request('supplier_id', '');
    $uploadSupplierObj = $uploadSupplierId !== ''
        ? collect($suppliers ?? [])->first(fn ($s) => (string) $s->id === $uploadSupplierId)
        : null;
    $uploadSupplierLabel = $uploadSupplierObj
        ? (string) ($uploadSupplierObj->supplier?->company_name ?: $uploadSupplierObj->name)
        : '';
@endphp

<dialog class="ui-native-dialog ui-infor-dialog" id="{{ $dialogId }}" aria-labelledby="uploadPoDocumentModalLabel" closedby="any">
    <div class="modal-dialog modal-dialog-scrollable modal-dialog-centered">
        <form method="POST" action="{{ route($routePrefix.'.upload-po') }}" enctype="multipart/form-data" id="uploadPoDocumentForm" data-async-submit data-po-document-upload data-async-summary-skip-file-errors="true" data-uploading="{{ __('po_documents.uploading') }}" data-offline="{{ __('po_documents.offline') }}">
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            @csrf
            <div class="modal-content">
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                    <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="uploadPoDocumentModalLabel">
                        {{ __('local_procurement.actions.upload_po_full') }}
                    </h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('local_invoice.actions.close')" data-ui-modal-close />
                </div>

                <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('local_procurement.documents.commands_label') }}">
                    <div class="ui-infor-dialog__commands-group">
                        <button type="submit" class="ui-ag-command ui-motion ui-focus-ring" id="btnSubmitPoUpload">
                            <x-ui.icon name="upload" size="xs" aria-hidden="true" />
                            <span class="ui-ag-command__label tw:font-bold">{{ __('local_invoice.form.document_upload') }}</span>
                        </button>
                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-po-upload-retry hidden>
                            <x-ui.icon name="refresh-cw" size="xs" aria-hidden="true" />
                            <span class="ui-ag-command__label">{{ __('po_documents.retry') }}</span>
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

                <p id="{{ $helpId }}" class="ui-infor-dialog__help" hidden>{{ __('local_procurement.documents.upload_help') }}</p>

                <div class="modal-body tw:space-y-4">
                    <div class="ui-infor-dialog__fields">
                        <label for="poUploadSupplierId" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                            {{ __('local_procurement.labels.supplier_partner') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <x-ui.browse-field
                                entity="suppliers"
                                name="supplier_id"
                                id="poUploadSupplierId"
                                mode="select"
                                context="local"
                                value-key="id"
                                :value="$uploadSupplierId"
                                :display-value="$uploadSupplierLabel"
                                :placeholder="__('local_procurement.labels.supplier_option')"
                                :required="true"
                                :input-class="$errors->has('supplier_id') ? 'is-invalid' : ''"
                            />
                            @error('supplier_id')
                                <div class="ui-field-error tw:text-ui-xs">{{ $message }}</div>
                            @enderror
                        </div>

                        <label for="poDocumentFile" class="ui-infor-dialog__label ui-infor-dialog__label--required">
                            {{ __('local_procurement.documents.file') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>:
                        </label>
                        <div class="ui-infor-dialog__control">
                            <x-ui.file-upload
                                variant="infor"
                                name="file"
                                id="poDocumentFile"
                                :label="__('local_procurement.documents.file')"
                                :helper="__('local_procurement.documents.upload_formats')"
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
                            <li>{{ __('local_procurement.surface.pdf_name') }}</li>
                            <li>{{ __('local_procurement.surface.zip_files') }}</li>
                        </ul>
                    </div>
                </div>

                <div class="ui-infor-dialog__statusbar">
                    <p data-po-upload-status role="status" aria-live="polite" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant"></p>
                    <progress data-po-upload-progress hidden max="100" aria-label="{{ __('po_documents.progress') }}"></progress>
                </div>
            </div>
        </form>
    </div>
</dialog>
