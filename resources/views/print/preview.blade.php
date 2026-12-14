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
        <h1 class="tw:sr-only">{{ __('table.print_dialog.tab_label', ['title' => $printTitle]) }}</h1>
        <p class="tw:m-0 tw:p-4 tw:text-ui-sm tw:text-on-surface-variant" role="status" data-print-preview-status>{{ __('table.print_dialog.preview_loading') }}</p>
        <div class="tw:m-4" data-print-preview-expired hidden>
            <x-ui.alert tone="warning">{{ __('table.print_dialog.preview_expired') }}</x-ui.alert>
        </div>
        <iframe
            class="ui-print-preview__frame tw:block tw:h-[calc(100dvh-1rem)] tw:w-full tw:border-0 tw:bg-surface-container"
            title="{{ __('table.print_dialog.preview_frame', ['title' => $printTitle]) }}"
            data-print-preview-frame
            hidden
        ></iframe>
    </section>
@endsection
