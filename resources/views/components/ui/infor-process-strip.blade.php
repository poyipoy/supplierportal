{{--
    Infor LN categorized process link strip (modeled on whinh2300m000 Receiving/Inbound/Outbound/Shipping).
    Accepts $groups: list of ['heading' => string, 'links' => list of ['label', 'href'?, 'modalTarget'?, 'icon'?, 'description'?, 'count'?]].
--}}
@props([
    'label',
    'title' => null,
    'description' => null,
    'groups' => [],
    'id' => null,
])

@php
    $headingId = $id ?? 'infor-process-strip-'.substr(md5($label), 0, 6);
@endphp

<section {{ $attributes->class(['ui-infor-process']) }} aria-labelledby="{{ $title ? $headingId : '' }}" @unless($title) aria-label="{{ $label }}" @endunless>
    @if(filled($title))
        <div class="ui-infor-process__head">
            <h2 class="ui-infor-group__title" id="{{ $headingId }}">{{ $title }}</h2>
            @if(filled($description))
                <p class="ui-infor-group__subtitle">{{ $description }}</p>
            @endif
        </div>
    @endif

    <nav class="ui-infor-process__groups" aria-label="{{ $label }}">
        @foreach($groups as $group)
            <div class="ui-infor-process__group">
                @if(! empty($group['heading']))
                    <h3 class="ui-infor-process__heading">{{ $group['heading'] }}</h3>
                @endif
                <ul class="ui-infor-process__list" role="list">
                    @foreach($group['links'] ?? [] as $link)
                        <li class="ui-infor-process__item">
                            @if(! empty($link['href']))
                                <a href="{{ $link['href'] }}" class="ui-infor-process__link ui-focus-ring ui-motion">
                                    @if(! empty($link['icon']))
                                        <x-ui.icon :name="$link['icon']" size="sm" class="ui-infor-process__icon" aria-hidden="true" />
                                    @endif
                                    <span class="ui-infor-process__body">
                                        <span class="ui-infor-process__label">{{ $link['label'] }}</span>
                                        @if(! empty($link['description']))
                                            <span class="ui-infor-process__desc">{{ $link['description'] }}</span>
                                        @endif
                                    </span>
                                    @isset($link['count'])
                                        <span class="ui-infor-process__count ui-tabular-nums">{{ $link['count'] }}</span>
                                    @endisset
                                </a>
                            @elseif(! empty($link['modalTarget']))
                                <button type="button" class="ui-infor-process__link ui-focus-ring ui-motion" data-ui-modal-open="{{ $link['modalTarget'] }}">
                                    @if(! empty($link['icon']))
                                        <x-ui.icon :name="$link['icon']" size="sm" class="ui-infor-process__icon" aria-hidden="true" />
                                    @endif
                                    <span class="ui-infor-process__body">
                                        <span class="ui-infor-process__label">{{ $link['label'] }}</span>
                                        @if(! empty($link['description']))
                                            <span class="ui-infor-process__desc">{{ $link['description'] }}</span>
                                        @endif
                                    </span>
                                </button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </nav>
</section>
