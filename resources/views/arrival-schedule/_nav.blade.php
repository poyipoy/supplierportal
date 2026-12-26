{{-- Rendered by the server for the page and every fragment, so the links always carry the current filters. --}}
@foreach(['po' => 'receipt', 'shipment' => 'truck', 'calendar' => 'calendar'] as $key => $icon)
    <a
        href="{{ route($portal.'.arrival-schedule.index', [...$keptQuery, 'tab' => $key]) }}"
        class="{{ \App\Support\Ui\ServerTabNav::linkClass('ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:pointer-coarse:min-h-[var(--ui-control-height-md)] tw:grow tw:items-center tw:justify-center tw:gap-2 tw:sm:grow-0 tw:rounded-ui-sm tw:px-3.5 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:bg-surface tw:not-aria-[current=page]:hover:text-on-surface tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground') }}"
        data-server-tab
        data-tab-name="{{ $key }}"
        @if($tab === $key) aria-current="page" @endif
    >
        <x-ui.icon :name="$icon" size="sm" class="tw:shrink-0" />
        <span>{{ __('arrival_schedule.tabs.'.$key) }}</span>
    </a>
@endforeach
