{{-- Document search: navbar button and dialog. Behaviour: resources/js/global-search*.js. Pages opt out
     with @section('hide-global-search'). --}}
@hasSection('hide-global-search')
@else
    <x-ui.icon-button
        icon="search"
        size="sm"
        class="topbar-icon-btn"
        :label="__('global_search.button_label')"
        data-global-search-open
        aria-haspopup="dialog"
        aria-keyshortcuts="Control+K Meta+K"
    />

    <dialog id="global-search-dialog" class="ui-native-dialog ui-global-search" closedby="any"
        data-global-search
        data-global-search-endpoint="{{ \App\Support\PortalPath::routePath('global-search.index') }}"
        aria-labelledby="global-search-title">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 id="global-search-title" class="modal-title tw:text-ui-lg tw:font-bold">{{ __('global_search.title') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('global_search.close') }}"></button>
                </div>
                <div class="modal-body ui-global-search__body">
                    <label for="global-search-input" class="tw:sr-only">{{ __('global_search.input_label') }}</label>
                    <div class="ui-global-search__input-wrap">
                        <input id="global-search-input" type="search" class="ui-input ui-global-search__input" role="combobox"
                            aria-expanded="false" aria-controls="global-search-results" aria-autocomplete="list"
                            aria-describedby="global-search-message" placeholder="{{ __('global_search.placeholder') }}"
                            autocomplete="off" spellcheck="false" enterkeyhint="search" maxlength="100"
                            data-global-search-input autofocus>
                        <progress class="ui-global-search__spinner" data-global-search-spinner aria-label="{{ __('global_search.loading') }}" hidden></progress>
                    </div>
                    <p id="global-search-message" class="ui-global-search__message" data-global-search-message></p>
                    <div data-global-search-retry hidden>
                        <x-ui.button variant="outline" size="sm">{{ __('global_search.retry') }}</x-ui.button>
                    </div>
                    <div id="global-search-results" class="ui-global-search__results" role="listbox"
                        aria-label="{{ __('global_search.results_label') }}" data-global-search-results data-locale-ignore hidden></div>
                    <p class="tw:sr-only" role="status" data-global-search-status data-locale-ignore></p>
                </div>
                <div class="modal-footer ui-global-search__keys" aria-hidden="true">
                    <span><kbd>&uarr;</kbd><kbd>&darr;</kbd> {{ __('global_search.key_move') }}</span>
                    <span><kbd>Enter</kbd> {{ __('global_search.key_open') }}</span>
                    <span><kbd>Esc</kbd> {{ __('global_search.key_close') }}</span>
                </div>
            </div>
        </div>
        <div hidden>
            <span data-gs-text="hint">{{ __('global_search.hint') }}</span>
            <span data-gs-text="short">{{ __('global_search.short') }}</span>
            <span data-gs-text="loading">{{ __('global_search.loading') }}</span>
            <span data-gs-text="count_one">{{ __('global_search.count_one') }}</span>
            <span data-gs-text="count_many">{{ __('global_search.count_many') }}</span>
            <span data-gs-text="more">{{ __('global_search.more') }}</span>
            <span data-gs-text="none">{{ __('global_search.none') }}</span>
            <span data-gs-text="none_searched">{{ __('global_search.none_searched') }}</span>
            <span data-gs-text="none_nothing">{{ __('global_search.none_nothing') }}</span>
            <span data-gs-text="error">{{ __('global_search.error') }}</span>
            <span data-gs-text="throttled">{{ __('global_search.throttled') }}</span>
        </div>
        <template data-global-search-icons>
            <span data-tone="success" class="tw:inline-flex tw:shrink-0" aria-hidden="true"><x-ui.icon name="circle-check" size="xs" /></span>
            <span data-tone="warning" class="tw:inline-flex tw:shrink-0" aria-hidden="true"><x-ui.icon name="triangle-alert" size="xs" /></span>
            <span data-tone="error" class="tw:inline-flex tw:shrink-0" aria-hidden="true"><x-ui.icon name="circle-alert" size="xs" /></span>
            <span data-tone="info" class="tw:inline-flex tw:shrink-0" aria-hidden="true"><x-ui.icon name="info" size="xs" /></span>
            <span data-tone="neutral" class="tw:inline-flex tw:shrink-0" aria-hidden="true"><x-ui.icon name="circle-dot" size="xs" /></span>
        </template>
    </dialog>
@endif
