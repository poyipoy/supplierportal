@extends('layouts.app')
@section('title', __('table.print_dialog.tab_label', ['title' => $printTitle]))
@section('page-title', __('table.print_dialog.tab_label', ['title' => $printTitle]))
@section('content')
    {{--
        Workspace print preview tab. The PDF bytes never leave the browser: the grid that built them
        stores a Blob on the top window (resources/js/print-job-store.js) and this tab embeds it in the
        browser's own PDF viewer, which carries the Print, Download and zoom controls.
    --}}
    <section
        class="ui-print-preview tw:flex tw:min-h-0 tw:flex-col"
        aria-label="{{ __('table.print_dialog.preview_frame', ['title' => $printTitle]) }}"
        data-print-preview
        data-print-job="{{ $printJob }}"
        data-print-title="{{ $printTitle }}"
    >
        <header class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:border-outline-variant tw:bg-surface tw:px-4 tw:py-2.5 tw:print:hidden">
            <h1 class="tw:m-0 tw:min-w-0 tw:truncate tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ $printTitle }}</h1>
            <div role="toolbar" aria-label="{{ __('table.print_dialog.commands_label') }}" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                <x-ui.button type="button" variant="primary" size="sm" data-print-preview-print>
                    <x-ui.icon name="printer" size="sm" />
                    <span>{{ __('table.print_dialog.print_action') }}</span>
                </x-ui.button>
                <x-ui.button type="button" variant="outline" size="sm" data-print-preview-download>
                    <x-ui.icon name="download" size="sm" />
                    <span>{{ __('table.print_dialog.preview_download') }}</span>
                </x-ui.button>
            </div>
        </header>
        <p class="tw:m-0 tw:p-4 tw:text-ui-sm tw:text-on-surface-variant tw:print:hidden" role="status" data-print-preview-status>{{ __('table.print_dialog.preview_loading') }}</p>
        <div class="tw:m-4 tw:print:hidden" data-print-preview-expired hidden>
            <x-ui.alert tone="warning">{{ __('table.print_dialog.preview_expired') }}</x-ui.alert>
        </div>
        <iframe
            class="ui-print-preview__frame tw:block tw:h-[calc(100dvh-4.25rem)] tw:w-full tw:border-0 tw:bg-surface-container"
            title="{{ __('table.print_dialog.preview_frame', ['title' => $printTitle]) }}"
            data-print-preview-frame
            hidden
        ></iframe>
        <div class="tw:flex tw:min-h-0 tw:flex-1 tw:items-center tw:justify-center tw:overflow-auto tw:bg-surface-container tw:p-4" data-print-preview-image-wrap hidden>
            <img
                class="tw:max-h-[calc(100dvh-6rem)] tw:max-w-full tw:object-contain"
                alt="{{ $printTitle }}"
                data-print-preview-image
                hidden
            >
        </div>
    </section>
@endsection
