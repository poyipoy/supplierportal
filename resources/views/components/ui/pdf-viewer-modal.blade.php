{{-- Unified in-page PDF & safe-image viewer modal for non-shell contexts (never opens a new browser tab). --}}
<dialog
    id="adasiPdfViewerModal"
    data-pdf-viewer-modal
    class="ui-native-dialog tw:w-[min(96vw,72rem)] tw:max-w-full tw:p-0"
    aria-labelledby="adasiPdfViewerTitle"
    data-label-loading="{{ __('table.print_dialog.preview_loading') }}"
    data-label-failed="{{ __('table.print_dialog.failed') }}"
    data-label-tab-prefix="{{ __('table.print_dialog.tab_label') }}"
    data-label-frame="{{ __('table.print_dialog.preview_frame') }}"
>
    <div class="modal-dialog tw:m-0 tw:max-w-none tw:w-full">
        <div class="modal-content tw:rounded-ui-md tw:border tw:border-outline tw:bg-dialog tw:text-on-surface tw:overflow-hidden">
            <header class="modal-header tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:bg-surface-container tw:px-4 tw:py-3 tw:print:hidden">
                <h3 id="adasiPdfViewerTitle" data-pdf-modal-title class="modal-title tw:m-0 tw:min-w-0 tw:flex-1 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">
                    {{ __('table.print_dialog.type_pdf') }}
                </h3>
                <div role="toolbar" aria-label="{{ __('table.print_dialog.commands_label') }}" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <x-ui.button type="button" variant="primary" size="sm" data-pdf-modal-print>
                        <x-ui.icon name="printer" size="sm" />
                        <span>{{ __('table.print_dialog.print_action') }}</span>
                    </x-ui.button>
                    <x-ui.button type="button" variant="outline" size="sm" data-pdf-modal-download>
                        <x-ui.icon name="download" size="sm" />
                        <span>{{ __('table.print_dialog.preview_download') }}</span>
                    </x-ui.button>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('table.print_dialog.close')" data-ui-modal-close />
                </div>
            </header>

            <div class="modal-body tw:p-0 tw:bg-surface-container">
                <p class="tw:m-0 tw:p-4 tw:text-ui-sm tw:text-on-surface-variant tw:print:hidden" role="status" data-pdf-modal-status hidden>
                    {{ __('table.print_dialog.preview_loading') }}
                </p>
                <iframe
                    class="tw:block tw:h-[78dvh] tw:w-full tw:border-0 tw:bg-surface-container"
                    title="{{ __('table.print_dialog.type_pdf') }}"
                    data-pdf-modal-frame
                    hidden
                ></iframe>
                <div class="tw:flex tw:max-h-[78dvh] tw:items-center tw:justify-center tw:overflow-auto tw:bg-surface-container tw:p-4" data-pdf-modal-image-wrap hidden>
                    <img
                        class="tw:max-h-[74dvh] tw:max-w-full tw:object-contain"
                        alt="{{ __('table.print_dialog.type_pdf') }}"
                        data-pdf-modal-image
                        hidden
                    >
                </div>
            </div>
        </div>
    </div>
</dialog>
