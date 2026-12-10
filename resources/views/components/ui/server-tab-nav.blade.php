@props([
    'label',
    // `wrap`: pills that wrap inside a max-width row (queues). `scroll`: one scrolling row (workspaces).
    'layout' => 'wrap',
])

{{--
    Server-rendered tab nav for AdasiServerTabs (`data-server-tabs-nav`, payload `nav`).
    The partial inside renders the links with App\Support\Ui\ServerTabNav::linkClass()/countClass().
    Card surface keeps the segmented pill bar; flush surface renders an Infor LN underline strip.
--}}
@if(\App\Support\Ui\Surface::flush())
    <nav aria-label="{{ $label }}" {{ $attributes->class([\App\Support\Ui\ServerTabNav::FLUSH_NAV]) }} data-server-tabs-nav>
        {{ $slot }}
    </nav>
@elseif($layout === 'scroll')
    <nav aria-label="{{ $label }}" {{ $attributes->class(['tw:inline-flex tw:w-full tw:sm:w-auto tw:gap-1.5 tw:overflow-x-auto tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1.5 tw:shadow-ui-surface']) }} data-server-tabs-nav>
        {{ $slot }}
    </nav>
@else
    <div class="tw:flex tw:max-w-full">
        <nav aria-label="{{ $label }}" {{ $attributes->class(['tw:flex tw:w-full tw:flex-wrap tw:items-center tw:gap-1.5 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1.5 tw:sm:inline-flex tw:sm:w-auto']) }} data-server-tabs-nav>
            {{ $slot }}
        </nav>
    </div>
@endif
