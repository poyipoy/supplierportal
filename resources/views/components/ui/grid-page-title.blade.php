@props(['title'])

{{--
    Page title for a grid-first page (Grid-First Workspace Contract, D5). Inside the workspace shell the
    tab already names the page, so the <h1> stays for screen readers only; outside it is one compact line.
    The optional `status` slot is page state that belongs above the grid (an alert), never an action.
--}}
@php
    $embedded = (bool) ($isWorkspaceEmbed ?? false);
    $isFlushTitle = \App\Support\Ui\Surface::flush();
@endphp

<h1 {{ $attributes->class([
    'tw:sr-only' => $embedded,
    'tw:m-0 tw:text-ui-lg tw:font-bold tw:tracking-tight tw:text-on-surface tw:text-balance' => ! $embedded && ! $isFlushTitle,
    'ui-session-band ui-flush-edge tw:m-0 tw:font-bold tw:text-on-surface tw:text-balance' => ! $embedded && $isFlushTitle,
]) }}>{{ $title }}</h1>

@isset($status)
    @if(trim((string) $status) !== '')
        {{ $status }}
    @endif
@endisset
