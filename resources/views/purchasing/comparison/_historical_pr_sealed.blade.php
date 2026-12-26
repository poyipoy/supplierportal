{{-- A sealed requisition has no quotation history to compare until its offers are opened. --}}
@php
    $shouldEmbedPrLinks = \App\Support\WorkspaceShell::enabled()
        && auth()->check()
        && \App\Support\WorkspaceShell::originatedFromEmbed(request());
    $safeClearPrUrl = $shouldEmbedPrLinks ? \App\Support\WorkspaceShell::appendEmbedParam($clearPrUrl) : $clearPrUrl;
@endphp
<div class="tw:flex tw:justify-end">
    <x-ui.button :href="$safeClearPrUrl" variant="ghost" size="sm" data-historical-clear-pr>
        <x-ui.icon name="x" size="sm" />
        <span>{{ __('purchasing.quotation_history.clear_pr') }}</span>
    </x-ui.button>
</div>
@include('purchasing.comparison._sealed_state', ['pr' => $pr])
