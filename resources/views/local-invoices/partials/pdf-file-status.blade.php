{{-- FIN-01: shows reading, unreadable, or no-match status under the file row. --}}
<p class="ui-file-checklist__note tw:m-0 tw:flex tw:items-start tw:gap-1.5 tw:px-4 tw:pb-3 tw:text-ui-xs tw:text-on-surface-variant" data-pdf-reading-status="{{ $source }}" aria-live="polite" hidden>
    <x-ui.icon name="info" size="xs" class="tw:mt-0.5 tw:shrink-0" aria-hidden="true" />
    <span data-pdf-reading-status-text></span>
</p>
