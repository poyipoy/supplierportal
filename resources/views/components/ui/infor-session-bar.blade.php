{{--
    Compact Infor LN session bar for dashboards (flush surface) with full card-surface fallback.
    On flush surface: single-row title + concise ASD-STE100 description (no eyebrow badge) + right-aligned
    command buttons (no ghost buttons). Inside the embedded workspace tab shell, the <h1> stays sr-only
    so the tab title is not duplicated visually.
--}}
@props([
    'title',
    'description' => null,
    'eyebrow' => null,
])

@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $embedded = (bool) ($isWorkspaceEmbed ?? false);
@endphp

@if($isFlush)
    <header {{ $attributes->class(['ui-infor-session-bar ui-flush-edge']) }}>
        <div class="ui-infor-session-bar__identity">
            <h1 @class([
                'tw:sr-only' => $embedded,
                'ui-infor-session-bar__title' => ! $embedded,
            ])>{{ $title }}</h1>
            @if(filled($description))
                <p class="ui-infor-session-bar__description">{{ $description }}</p>
            @endif
        </div>

        @isset($actions)
            @if(trim((string) $actions) !== '')
                <div class="ui-infor-session-bar__actions">
                    {{ $actions }}
                </div>
            @endif
        @endisset
    </header>
@else
    <x-ui.page-header
        :title="$title"
        :description="$description"
        :eyebrow="$eyebrow"
        {{ $attributes }}
    >
        @isset($actions)
            <x-slot:actions>{{ $actions }}</x-slot:actions>
        @endisset
    </x-ui.page-header>
@endif
