@props([
    'type',
    'document',
    'headingLevel' => 'h2',
])

{{--
    History of one document the current user was already allowed to open.
    DocumentTimelineService removes everything this viewer may not read.
--}}
@php
    $timeline = app(\App\Services\Timeline\DocumentTimelineService::class)->for($type, $document, auth()->user());
    $formatter = app(\App\Services\RegionalDisplayFormatter::class);
    $headingTag = in_array($headingLevel, ['h2', 'h3', 'h4'], true) ? $headingLevel : 'h2';
@endphp

<div {{ $attributes->class('tw:flex tw:min-w-0 tw:flex-col tw:gap-3') }}>
    @foreach($timeline['notices'] as $notice)
        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ $notice }}</p>
    @endforeach

    @if($timeline['entries'] === [])
        <x-ui.empty-state icon="history" :title="__('timeline.empty')" :compact="true" :heading-level="$headingTag" />
    @else
        <ol class="ui-smart-panel-timeline" aria-label="{{ __('timeline.label') }}">
            @foreach($timeline['entries'] as $entry)
                <li class="ui-smart-panel-timeline__item">
                    <span class="ui-smart-panel-timeline__marker {{ $entry['tone'] === 'neutral' ? '' : 'ui-smart-panel-timeline__marker--'.$entry['tone'] }}" aria-hidden="true"></span>
                    <div class="ui-smart-panel-node tw:flex tw:flex-col tw:gap-1 tw:break-words">
                        <{{ $headingTag }} class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ $entry['title'] }}
                            @if($entry['reference'])
                                <span class="tw:font-normal tw:text-on-surface-variant">· {{ $entry['reference'] }}</span>
                            @endif
                        </{{ $headingTag }}>
                        @if(! empty($entry['target_at']))
                            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface">
                                @if(! empty($entry['previous_at']))
                                    {{ __('purchasing.deadline.previous') }}:
                                    <time class="ui-tabular-nums" datetime="{{ $entry['previous_at']->utc()->toIso8601ZuluString() }}">{{ $formatter->zonedTimestamp($entry['previous_at'], 'datetime_comma') }}</time>.
                                @endif
                                {{ __('purchasing.deadline.new') }}:
                                <time class="ui-tabular-nums" datetime="{{ $entry['target_at']->utc()->toIso8601ZuluString() }}">{{ $formatter->zonedTimestamp($entry['target_at'], 'datetime_comma') }}</time>
                            </p>
                        @elseif($entry['status_text'])
                            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface">{{ $entry['status_text'] }}</p>
                        @endif
                        <p class="tw:m-0 tw:flex tw:flex-wrap tw:gap-x-2 tw:text-ui-xs tw:text-on-surface-variant">
                            <span>{{ __('timeline.actor.by', ['actor' => $entry['actor']]) }}</span>
                            <time class="ui-tabular-nums" datetime="{{ $entry['occurred_at']->toIso8601String() }}">{{ $formatter->zonedTimestamp($entry['occurred_at'], 'datetime_comma') }}</time>
                        </p>
                        @if($entry['reason'])
                            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface">
                                <span class="tw:font-semibold">{{ __('timeline.reason.label') }}:</span>
                                <span class="tw:whitespace-pre-line">{{ $entry['reason'] }}</span>
                            </p>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    @endif
</div>
