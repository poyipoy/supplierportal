@extends('layouts.app')

@section('title', __('customization.title'))
@section('page-title', __('navigation.customization'))

@section('content')
@php
    $sectionNav = [
        'appearance' => __('customization.sections.appearance'),
        'workspace-behavior' => __('customization.sections.workspace_behavior'),
        'language-region' => __('customization.sections.region'),
        'dashboard-layout' => __('customization.dashboard_layout'),
        'quick-access' => __('customization.sections.quick_access'),
        'saved-views' => __('customization.sections.saved_views'),
    ];

    $submittedQuickAccess = old('quick_access');
    $quickAccessSelection = is_array($submittedQuickAccess) ? $submittedQuickAccess : $selectedQuickAccess;

    $submittedDashboard = old('dashboard');
    $dashboardRows = $dashboardWidgets;
    if (is_array($submittedDashboard) && is_array($submittedDashboard['order'] ?? null)) {
        $trustedRows = array_column($dashboardWidgets, null, 'key');
        $orderedRows = [];
        foreach ($submittedDashboard['order'] as $submittedKey) {
            if (is_string($submittedKey) && isset($trustedRows[$submittedKey])) {
                $orderedRows[$submittedKey] = $trustedRows[$submittedKey];
            }
        }
        foreach ($trustedRows as $key => $row) {
            $orderedRows[$key] ??= $row;
        }
        $dashboardRows = array_values($orderedRows);
    }
    $hiddenDashboardKeys = is_array($submittedDashboard)
        ? (is_array($submittedDashboard['hidden'] ?? null) ? $submittedDashboard['hidden'] : [])
        : array_column(array_filter($dashboardWidgets, fn ($widget) => ! $widget['visible']), 'key');

    // Baseline for client-side dirty tracking: always the persisted layout, never the
    // old()-reassembled $dashboardRows above (which only reflects a just-rejected submission).
    $dashboardSavedOrder = array_column($dashboardWidgets, 'key');
    $dashboardSavedHidden = array_column(array_filter($dashboardWidgets, fn ($widget) => ! $widget['visible']), 'key');

    $alpineConfig = [
        'densityKeys' => config('user_preferences.densities'),
        'densityLabels' => __('customization.density_levels'),
        'saved' => [
            'theme' => $preferences['theme'], 'shell_style' => $preferences['shell_style'], 'accent' => $preferences['accent'], 'density' => $preferences['density'],
            'sidebar_state' => $preferences['sidebar_state'], 'quick_flow' => (bool) ($preferences['quick_flow'] ?? $defaults['quick_flow'] ?? false), 'page_size' => (string) $preferences['page_size'],
            'locale' => $preferences['locale'], 'timezone' => $preferences['timezone'], 'date_format' => $preferences['date_format'],
            'time_format' => $preferences['time_format'], 'number_format' => $preferences['number_format'],
            'country_code' => (string) ($preferences['country_code'] ?? ''), 'import_timezone' => (string) ($preferences['import_timezone'] ?? ''),
            'dashboardOrder' => $dashboardSavedOrder, 'dashboardHidden' => $dashboardSavedHidden,
            'quickAccess' => $selectedQuickAccess,
        ],
        'defaults' => [
            'theme' => $defaults['theme'], 'shell_style' => $defaults['shell_style'], 'accent' => $defaults['accent'], 'density' => $defaults['density'],
            'sidebar_state' => $defaults['sidebar_state'], 'quick_flow' => (bool) ($defaults['quick_flow'] ?? false), 'page_size' => (string) $defaults['page_size'],
            'locale' => $defaults['locale'], 'timezone' => $defaults['timezone'], 'date_format' => $defaults['date_format'],
            'time_format' => $defaults['time_format'], 'number_format' => $defaults['number_format'],
            'country_code' => '', 'import_timezone' => '',
            'dashboardOrder' => $dashboardDefaultOrder,
        ],
        'otherContextCount' => $otherContextQuickAccessCount,
        'quickAccessLimit' => $quickAccessLimit,
        'hasServerErrors' => $errors->any(),
        'sampleIso' => $regionalSample['iso'],
        'sampleNumber' => $regionalSample['number'],
        'registry' => $regionalFormatRegistry,
        'importTimezone' => $importTimezone ? ['countryDefaults' => $importTimezone['countryDefaults']] : null,
        'locale' => $preferences['locale'],
        'copy' => [
            'densityValue' => __('customization.density_value'),
            'densitySpec' => __('customization.density_spec', ['row' => ':row', 'cell' => ':cell']),
            'unsaved' => __('customization.unsaved_changes', ['count' => ':count']),
            'noChanges' => __('customization.no_unsaved_changes'),
            'sectionReset' => __('customization.reset_section_announcement'),
            'discarded' => __('customization.discard_announcement'),
            'followsCurrentDisplay' => __('customization.live_sample_system'),
            'importAutoWithZone' => __('customization.import_timezone.auto_with_zone', ['zone' => ':zone']),
            'quickAccessCount' => __('customization.quick_access_count', ['count' => ':count', 'limit' => ':limit']),
            'quickAccessLimitReached' => __('customization.quick_access_limit_reached'),
        ],
    ];
@endphp

<x-account.shell active="customization">
    <x-slot:sections>
        @foreach($sectionNav as $sectionId => $sectionLabel)
            <li>
                <a href="#{{ $sectionId }}" data-section-nav-link class="ui-focus-ring tw:flex tw:min-h-8 tw:items-center tw:rounded-ui-sm tw:ps-7 tw:pe-2.5 tw:py-1.5 tw:text-ui-xs tw:text-on-surface-variant tw:no-underline tw:transition-colors tw:hover:bg-surface-container tw:hover:text-on-surface">
                    {{ $sectionLabel }}
                </a>
            </li>
        @endforeach
    </x-slot:sections>
    <x-slot:mobileSections>
        @foreach($sectionNav as $sectionId => $sectionLabel)
            <a href="#{{ $sectionId }}" data-section-nav-link class="ui-focus-ring tw:flex tw:min-h-[2.5rem] tw:pointer-coarse:min-h-[3rem] tw:shrink-0 tw:whitespace-nowrap tw:items-center tw:border-0 tw:border-b-[2.5px] tw:border-solid tw:border-transparent tw:px-[0.875rem] tw:py-[0.375rem] tw:text-[0.875rem] tw:leading-tight tw:font-semibold tw:text-on-surface-variant tw:no-underline tw:transition-colors tw:hover:text-on-surface">
                {{ $sectionLabel }}
            </a>
        @endforeach
    </x-slot:mobileSections>

    <div class="tw:grid tw:gap-5">
        <x-ui.page-header
            :title="__('navigation.customization')"
            :description="__('customization.description')"
        />

        @if($errors->any())
            <x-ui.alert tone="error" :title="__('customization.review')">
                <ul class="tw:m-0 tw:list-disc tw:pl-5">
                    @foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach
                </ul>
            </x-ui.alert>
        @endif

        <form
            method="POST"
            action="{{ route('profile.customization.update') }}"
            id="customizationForm"
            data-track-unsaved="false"
            class="tw:grid tw:gap-5"
            x-data="customizationForm(@js($alpineConfig))"
        >
            @csrf
            @method('PATCH')
            <input type="hidden" name="supplier_context" value="{{ $supplierContext ?? '' }}">

            {{-- Appearance & display ----------------------------------------------------- --}}
            <x-ui.card id="appearance" data-settings-section aria-labelledby="appearance-title">
                <x-slot:header>
                    <h2 id="appearance-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('customization.sections.appearance') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.sections.appearance_help') }}</p>
                </x-slot:header>
                <x-slot:actions>
                    <x-ui.button type="button" variant="ghost" size="sm" x-on:click="resetSection('appearance')">
                        <x-ui.icon name="rotate-ccw" size="xs" />
                        <span>{{ __('customization.reset_section') }}</span>
                    </x-ui.button>
                </x-slot:actions>
                <div class="tw:grid tw:gap-5">
                    {{-- Sub-group 1: Theme & Shell Style (aligned horizontal control baseline) --}}
                    <div class="tw:grid tw:grid-cols-1 tw:items-start tw:gap-5 tw:md:grid-cols-2">
                        <fieldset class="tw:m-0 tw:grid tw:min-w-0 tw:content-start tw:gap-1.5 tw:border-0 tw:p-0" aria-describedby="theme-help @error('theme') theme-error @enderror">
                            <legend class="tw:p-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.theme') }}</legend>
                            <div class="ui-segmented" role="radiogroup" aria-label="{{ __('customization.theme') }}">
                                @foreach(['light' => __('customization.choices.light'), 'system' => __('customization.choices.system'), 'dark' => __('customization.choices.dark')] as $value => $label)
                                    <label class="ui-segmented__option">
                                        <input type="radio" name="theme" value="{{ $value }}" @checked(old('theme', $preferences['theme']) === $value) aria-invalid="{{ $errors->has('theme') ? 'true' : 'false' }}">
                                        <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p id="theme-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.theme_help') }}</p>
                            @error('theme')<p id="theme-error" class="tw:m-0 tw:text-ui-xs tw:text-error">{{ $message }}</p>@enderror
                        </fieldset>

                        <fieldset class="tw:m-0 tw:grid tw:min-w-0 tw:content-start tw:gap-1.5 tw:border-0 tw:p-0" aria-describedby="shell-style-help @error('shell_style') shell-style-error @enderror">
                            <legend class="tw:p-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.shell_style') }}</legend>
                            <div class="ui-segmented" role="radiogroup" aria-label="{{ __('customization.shell_style') }}">
                                @foreach($shellStyleChoices as $value => $label)
                                    <label class="ui-segmented__option">
                                        <input type="radio" name="shell_style" value="{{ $value }}" @checked(old('shell_style', $preferences['shell_style']) === $value) aria-invalid="{{ $errors->has('shell_style') ? 'true' : 'false' }}">
                                        <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p id="shell-style-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.shell_style_help') }}</p>
                            @error('shell_style')<p id="shell-style-error" class="tw:m-0 tw:text-ui-xs tw:text-error">{{ $message }}</p>@enderror
                        </fieldset>
                    </div>

                    {{-- Sub-group 2: Accent color paired with non-interactive live specimen --}}
                    <div class="tw:grid tw:grid-cols-1 tw:items-start tw:gap-5 tw:border-t tw:border-outline-variant tw:pt-5 tw:md:grid-cols-2">
                        <fieldset class="tw:m-0 tw:grid tw:min-w-0 tw:content-start tw:gap-1.5 tw:border-0 tw:p-0" aria-describedby="accent-help @error('accent') accent-error @enderror">
                            <legend class="tw:p-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.accent') }}</legend>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2" role="radiogroup" aria-label="{{ __('customization.accent') }}">
                                @foreach($accentChoices as $value => $label)
                                    <label class="ui-swatch-option">
                                        <input type="radio" name="accent" value="{{ $value }}" @checked(old('accent', $preferences['accent']) === $value) aria-invalid="{{ $errors->has('accent') ? 'true' : 'false' }}" aria-label="{{ $label }}">
                                        <span class="ui-swatch" data-accent-swatch="{{ $value }}" aria-hidden="true"></span>
                                        <span class="tw:text-ui-xs">{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p id="accent-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.accent_help') }}</p>
                            @error('accent')<p id="accent-error" class="tw:m-0 tw:text-ui-xs tw:text-error">{{ $message }}</p>@enderror
                        </fieldset>

                        <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-1.5" aria-hidden="true">
                            <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.preview.title') }}</p>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3 tw:py-2.5">
                                <span class="ui-customization-specimen ui-customization-specimen--primary">{{ __('customization.preview.primary_action') }}</span>
                                <span class="ui-customization-specimen ui-customization-specimen--outline">{{ __('customization.preview.secondary_action') }}</span>
                                <x-ui.status-chip tone="success">{{ __('customization.preview.status_a') }}</x-ui.status-chip>
                                <x-ui.status-chip tone="warning">{{ __('customization.preview.status_b') }}</x-ui.status-chip>
                            </div>
                            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.preview.help') }}</p>
                        </div>
                    </div>

                    {{-- Sub-group 3: Interface Density --}}
                    <div class="tw:border-t tw:border-outline-variant tw:pt-5">
                        <fieldset id="density-fieldset" class="ui-density-fieldset tw:m-0 tw:grid tw:gap-2.5 tw:border-0 tw:p-0" aria-describedby="density-help @error('density') density-error @enderror">
                            <legend id="density-label" class="tw:p-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.density') }}</legend>
                            <p id="density-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.density_help') }}</p>
                            <div class="ui-density-layout">
                                <div class="ui-density-controls">
                                    @php
                                        $selectedDensity = $densityPreview ?? $preferences['density'];
                                        $densityPosition = array_search($selectedDensity, config('user_preferences.densities'), true) + 1;
                                        $densitySpecs = [
                                            'spacious' => ['row' => 44, 'cell' => 12],
                                            'comfortable' => ['row' => 40, 'cell' => 10],
                                            'balanced' => ['row' => 36, 'cell' => 8],
                                            'compact' => ['row' => 32, 'cell' => 6],
                                            'dense' => ['row' => 28, 'cell' => 4],
                                        ];
                                        $activeDensitySpec = $densitySpecs[$selectedDensity] ?? $densitySpecs['comfortable'];
                                    @endphp
                                    <select id="density" name="density" data-native-select="true" aria-labelledby="density-label" aria-describedby="density-help density-direction density-preview-help @error('density') density-error @enderror" aria-invalid="{{ $errors->has('density') ? 'true' : 'false' }}" class="ui-input tw:min-h-11 tw:w-full">
                                        @foreach(config('user_preferences.densities') as $value)
                                            <option value="{{ $value }}" @selected($selectedDensity === $value)>{{ __('customization.density_levels.'.$value) }}</option>
                                        @endforeach
                                    </select>
                                    <div class="ui-density-active tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3 tw:py-2">
                                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                            <output for="density-range" aria-live="off" data-density-label>{{ __('customization.density_levels.'.$selectedDensity) }}</output>
                                            <span class="ui-density-spec ui-tabular-nums" data-density-spec>{{ __('customization.density_spec', $activeDensitySpec) }}</span>
                                        </div>
                                        <span class="ui-density-unsaved-slot tw:text-ui-xs tw:text-on-surface-variant"><span data-density-unsaved @if($selectedDensity === $preferences['density']) hidden @endif>{{ __('customization.density_unsaved') }}</span></span>
                                    </div>
                                    <input type="range" id="density-range" min="1" max="5" step="1" value="{{ $densityPosition }}" data-density-slider class="ui-density-range" aria-labelledby="density-label" aria-describedby="density-help density-direction density-preview-help @error('density') density-error @enderror" aria-valuetext="{{ __('customization.density_value', ['label' => __('customization.density_levels.'.$selectedDensity), 'position' => $densityPosition, 'count' => 5]) }}" aria-invalid="{{ $errors->has('density') ? 'true' : 'false' }}" hidden disabled>
                                    <div id="density-direction" class="ui-density-direction tw:text-ui-xs tw:text-on-surface-variant"><span>{{ __('customization.density_spacious_direction') }}</span><span>{{ __('customization.density_dense_direction') }}</span></div>
                                    <div class="ui-density-stops" role="group" aria-labelledby="density-label">
                                        @foreach(config('user_preferences.densities') as $value)
                                            <button
                                                type="button"
                                                class="ui-density-stop ui-focus-ring"
                                                data-density-stop="{{ $value }}"
                                                data-density-position="{{ $loop->iteration }}"
                                                data-active="{{ $selectedDensity === $value ? 'true' : 'false' }}"
                                                data-saved="{{ $preferences['density'] === $value ? 'true' : 'false' }}"
                                                aria-pressed="{{ $selectedDensity === $value ? 'true' : 'false' }}"
                                                title="{{ $preferences['density'] === $value ? __('customization.density_levels.'.$value).' ('.__('customization.density_saved_marker').')' : __('customization.density_levels.'.$value) }}"
                                            >
                                                <span class="ui-density-stop__tick" aria-hidden="true"></span>
                                                <span class="tw:max-w-full tw:truncate">{{ __('customization.density_levels.'.$value) }}</span>
                                                <span class="ui-density-stop__saved-dot" aria-hidden="true"></span>
                                            </button>
                                        @endforeach
                                    </div>
                                    <p id="density-preview-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.density_preview_help') }}</p>
                                    @error('density')<p id="density-error" class="tw:m-0 tw:text-ui-xs tw:text-error">{{ $message }}</p>@enderror
                                </div>
                                <div class="ui-density-preview-frame tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3" aria-hidden="true">
                                    <div class="ui-density-preview">@include('profile.partials.density-preview')</div>
                                </div>
                            </div>
                        </fieldset>
                    </div>
                </div>
            </x-ui.card>

            {{-- Workspace & behavior -------------------------------------------------------- --}}
            <x-ui.card id="workspace-behavior" data-settings-section aria-labelledby="workspace-behavior-title">
                <x-slot:header>
                    <h2 id="workspace-behavior-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('customization.sections.workspace_behavior') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.sections.workspace_behavior_help') }}</p>
                </x-slot:header>
                <x-slot:actions>
                    <x-ui.button type="button" variant="ghost" size="sm" x-on:click="resetSection('workspace')">
                        <x-ui.icon name="rotate-ccw" size="xs" />
                        <span>{{ __('customization.reset_section') }}</span>
                    </x-ui.button>
                </x-slot:actions>
                <div class="tw:grid tw:gap-5">
                    <div class="tw:grid tw:grid-cols-1 tw:items-start tw:gap-5 tw:md:grid-cols-2">
                        <fieldset class="tw:m-0 tw:grid tw:min-w-0 tw:content-start tw:gap-1.5 tw:border-0 tw:p-0" aria-describedby="sidebar-state-help @error('sidebar_state') sidebar-state-error @enderror">
                            <legend class="tw:p-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.sidebar_default') }}</legend>
                            <div class="ui-segmented" role="radiogroup" aria-label="{{ __('customization.sidebar_default') }}">
                                @foreach(['expanded' => __('customization.choices.expanded'), 'collapsed' => __('customization.choices.collapsed')] as $value => $label)
                                    <label class="ui-segmented__option">
                                        <input type="radio" name="sidebar_state" value="{{ $value }}" @checked(old('sidebar_state', $preferences['sidebar_state']) === $value) aria-invalid="{{ $errors->has('sidebar_state') ? 'true' : 'false' }}">
                                        <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p id="sidebar-state-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.sidebar_default_help') }}</p>
                            @error('sidebar_state')<p id="sidebar-state-error" class="tw:m-0 tw:text-ui-xs tw:text-error">{{ $message }}</p>@enderror
                        </fieldset>

                        <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-1.5">
                            <label for="page_size" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.rows') }}</label>
                            <select id="page_size" name="page_size" class="ui-input ui-tabular-nums tw:min-h-10 tw:w-full" aria-invalid="{{ $errors->has('page_size') ? 'true' : 'false' }}" aria-describedby="page-size-help @error('page_size') page-size-error @enderror">
                                @foreach(config('user_preferences.page_sizes') as $size)
                                    <option value="{{ $size }}" @selected((int) old('page_size', $preferences['page_size']) === $size)>{{ $size }}</option>
                                @endforeach
                            </select>
                            <p id="page-size-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.data_help') }}</p>
                            @error('page_size')<p id="page-size-error" class="tw:m-0 tw:text-ui-xs tw:text-error">{{ $message }}</p>@enderror
                        </div>
                    </div>

                    <div class="tw:grid tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-4 tw:py-3">
                        <input type="hidden" name="quick_flow" value="0">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-4">
                            <div class="tw:min-w-0 tw:flex-1">
                                <label for="quick_flow" class="tw:block tw:cursor-pointer tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('customization.quick_flow.label') }}
                                </label>
                                <p id="quick-flow-help" class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">
                                    {{ __('customization.quick_flow.help') }}
                                </p>
                            </div>
                            <x-ui.switch
                                id="quick_flow"
                                name="quick_flow"
                                value="1"
                                :checked="(bool) old('quick_flow', $preferences['quick_flow'])"
                                aria-describedby="quick-flow-help{{ $errors->has('quick_flow') ? ' quick-flow-error' : '' }}"
                                aria-invalid="{{ $errors->has('quick_flow') ? 'true' : 'false' }}"
                            />
                        </div>
                        @error('quick_flow')<p id="quick-flow-error" class="tw:m-0 tw:text-ui-xs tw:text-error">{{ $message }}</p>@enderror
                    </div>
                </div>
            </x-ui.card>

            {{-- Language & region ----------------------------------------------------------- --}}
            <x-ui.card id="language-region" data-settings-section aria-labelledby="language-region-title">
                <x-slot:header>
                    <h2 id="language-region-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('customization.sections.region') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.sections.region_help') }}</p>
                </x-slot:header>
                <x-slot:actions>
                    <x-ui.button type="button" variant="ghost" size="sm" x-on:click="resetSection('region')">
                        <x-ui.icon name="rotate-ccw" size="xs" />
                        <span>{{ __('customization.reset_section') }}</span>
                    </x-ui.button>
                </x-slot:actions>
                <div class="ui-density-settings-body tw:grid tw:p-0">
                    <div class="tw:grid tw:grid-cols-1 tw:items-start tw:gap-5 tw:md:grid-cols-2">
                        <fieldset class="tw:m-0 tw:grid tw:min-w-0 tw:content-start tw:gap-1.5 tw:border-0 tw:p-0" aria-describedby="language-help @error('locale') language-error @enderror">
                            <legend class="tw:p-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.language.label') }}</legend>
                            <div class="ui-segmented" role="radiogroup" aria-label="{{ __('customization.language.label') }}">
                                @foreach(config('user_preferences.locales') as $value => $label)
                                    <label class="ui-segmented__option">
                                        <input type="radio" name="locale" value="{{ $value }}" @checked(old('locale', $preferences['locale']) === $value) aria-invalid="{{ $errors->has('locale') ? 'true' : 'false' }}">
                                        <span>{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p id="language-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.language.help') }} {{ __('customization.language_applies_after_save') }}</p>
                            @error('locale')<p id="language-error" class="tw:m-0 tw:text-ui-xs tw:text-error">{{ $message }}</p>@enderror
                        </fieldset>

                        <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-1.5">
                            <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.live_sample_label') }}</p>
                            <div class="tw:flex tw:min-h-10 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3.5">
                                <x-ui.icon name="calendar-clock" size="xs" class="tw:shrink-0 tw:text-on-surface-variant" />
                                <p class="ui-tabular-nums tw:m-0 tw:truncate tw:text-ui-sm tw:font-semibold tw:text-on-surface" x-text="regionalSample"></p>
                            </div>
                        </div>
                    </div>

                    <div class="tw:grid tw:grid-cols-1 tw:gap-5 tw:border-t tw:border-outline-variant tw:pt-5 tw:md:grid-cols-2">
                        @php
                            $regionalFields = [
                                'timezone' => ['label' => __('customization.timezone'), 'choices' => 'timezones', 'help' => __('customization.timezone_help')],
                                'date_format' => ['label' => __('customization.date_format'), 'choices' => 'date_formats', 'help' => __('customization.date_help')],
                                'time_format' => ['label' => __('customization.time_format'), 'choices' => 'time_formats', 'help' => __('customization.time_help')],
                                'number_format' => ['label' => __('customization.number_format'), 'choices' => 'number_formats', 'help' => __('customization.number_help')],
                            ];
                        @endphp
                        @foreach($regionalFields as $field => $control)
                            <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-1.5">
                                <label for="regional-{{ $field }}" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $control['label'] }}</label>
                                <select id="regional-{{ $field }}" name="{{ $field }}" class="ui-input tw:min-h-10 tw:w-full" aria-describedby="regional-{{ $field }}-help{{ $errors->has($field) ? ' regional-'.$field.'-error' : '' }}" aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}">
                                    @foreach($regionalChoices[$control['choices']] as $value => $choice)
                                        <option value="{{ $value }}" @selected(old($field, $preferences[$field]) === $value)>{{ __($choice['label']) }}</option>
                                    @endforeach
                                </select>
                                <p id="regional-{{ $field }}-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ $control['help'] }}</p>
                                @error($field)<p id="regional-{{ $field }}-error" class="tw:m-0 tw:text-ui-xs tw:text-error">{{ $message }}</p>@enderror
                            </div>
                        @endforeach
                    </div>

                    @if($importTimezone)
                        <div class="tw:border-t tw:border-outline-variant tw:pt-5">
                            <fieldset class="tw:m-0 tw:grid tw:min-w-0 tw:gap-3.5 tw:border-0 tw:p-0" aria-describedby="import-timezone-help" data-import-timezone>
                                <legend class="tw:p-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.import_timezone.title') }}</legend>
                                <p id="import-timezone-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.import_timezone.help') }}</p>
                                <div class="tw:grid tw:grid-cols-1 tw:gap-5 tw:md:grid-cols-2">
                                    <x-ui.searchable-select
                                        class="tw:content-start"
                                        label-class="tw:text-ui-sm tw:font-semibold tw:text-on-surface"
                                        :show-sublabel-on-trigger="false"
                                        name="country_code"
                                        id="regional-country_code"
                                        :label="__('customization.import_timezone.country')"
                                        :helper="__('customization.import_timezone.country_help')"
                                        :value="$preferences['country_code'] ?? ''"
                                        :options="collect($importTimezone['countries'])->map(fn ($name, $code) => ['value' => $code, 'label' => $name, 'sublabel' => $code.' · '.$importTimezone['countryDefaults'][$code], 'searchKeywords' => $name.' '.$code])->all()"
                                        :placeholder="__('customization.import_timezone.country_none')"
                                        :search-placeholder="__('customization.import_timezone.search')"
                                    />
                                    <div class="tw:grid tw:content-start tw:gap-1.5">
                                        <x-ui.searchable-select
                                            class="tw:content-start"
                                            label-class="tw:text-ui-sm tw:font-semibold tw:text-on-surface"
                                            :show-sublabel-on-trigger="false"
                                            name="import_timezone"
                                            id="regional-import_timezone"
                                            :label="__('customization.import_timezone.zone')"
                                            :helper="__('customization.import_timezone.zone_help')"
                                            :value="$preferences['import_timezone'] ?? ''"
                                            :options="['system' => ['value' => 'system', 'label' => __('customization.import_timezone.system')], ...collect($importTimezone['zones'])->map(fn ($offset, $zone) => ['value' => $zone, 'label' => $zone, 'sublabel' => $offset])->all()]"
                                            :placeholder="__('customization.import_timezone.auto')"
                                            :search-placeholder="__('customization.import_timezone.search')"
                                        />
                                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" x-show="importAutoNote" x-text="importAutoNote" aria-live="polite"></p>
                                    </div>
                                </div>
                            </fieldset>
                        </div>
                    @endif
                </div>
            </x-ui.card>

            {{-- Dashboard layout --------------------------------------------------------------- --}}
            @php
                $hasDashboardErrors = $errors->has('dashboard') || $errors->has('dashboard.*');
            @endphp
            <x-ui.card id="dashboard-layout" data-settings-section aria-labelledby="dashboard-layout-title" data-dashboard-section>
                <x-slot:header>
                    <h2 id="dashboard-layout-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('customization.dashboard_layout') }}</h2>
                    <p id="dashboard-layout-help" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.dashboard_help') }}</p>
                </x-slot:header>
                @if(count($dashboardRows))
                    <x-slot:actions>
                        @if($dashboardAudience !== null)
                            <x-ui.button :href="route(config('dashboard_widgets.audiences')[$dashboardAudience]['route'], ['customize' => 1])" variant="outline" size="sm"><x-ui.icon name="square-pen" size="xs" />{{ __('customization.dashboard_edit_on_dashboard') }}</x-ui.button>
                        @endif
                        <x-ui.button type="button" variant="ghost" size="sm" x-on:click="resetSection('dashboard')">
                            <x-ui.icon name="rotate-ccw" size="xs" />
                            <span>{{ __('customization.reset_section') }}</span>
                        </x-ui.button>
                    </x-slot:actions>
                @endif
                <div class="ui-density-settings-body tw:grid tw:p-0">
                    @if(count($dashboardRows))
                        <fieldset class="tw:m-0 tw:min-w-0 tw:border-0 tw:p-0" aria-describedby="dashboard-layout-help{{ $hasDashboardErrors ? ' dashboard-layout-error' : '' }}">
                            <legend class="tw:sr-only">{{ __('customization.panels') }}</legend>
                            @php
                                // Literal strings so the Tailwind scanner emits them. Keep identical to TILE_SPAN_CLASSES in resources/js/dashboard-layout-core.js.
                                $tileSpanClasses = [
                                    3 => 'tw:col-span-3', 4 => 'tw:col-span-4', 5 => 'tw:col-span-5', 6 => 'tw:col-span-6',
                                    7 => 'tw:col-span-7', 8 => 'tw:col-span-8', 9 => 'tw:col-span-9', 12 => 'tw:col-span-12',
                                ];
                                $tileKindIcons = ['metrics' => 'gauge', 'chart' => 'chart-no-axes-combined', 'table' => 'table', 'list' => 'list', 'summary' => 'file-text'];
                                $tileEffectiveSpans = \App\Services\Dashboard\DashboardWidgetService::computeEffectiveSpans(array_map(
                                    fn (array $widget): array => ['key' => $widget['key'], 'span' => $widget['span'], 'visible' => ! in_array($widget['key'], $hiddenDashboardKeys, true)],
                                    $dashboardRows,
                                ));
                            @endphp
                            {{-- A miniature of the dashboard grid: each tile is as wide as its panel will be, so hiding or moving one shows its effect before saving. --}}
                            <ol class="tw:m-0 tw:grid tw:list-none tw:grid-cols-12 tw:gap-2.5 tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3" data-dashboard-controls>
                                @foreach($dashboardRows as $widget)
                                    @php
                                        $tileHidden = in_array($widget['key'], $hiddenDashboardKeys, true);
                                        $tileSpan = $tileHidden ? $widget['span'] : ($tileEffectiveSpans[$widget['key']] ?? 12);
                                    @endphp
                                    <li class="{{ $tileSpanClasses[$tileSpan] ?? $tileSpanClasses[12] }} tw:flex tw:min-w-0 tw:flex-col tw:gap-2.5 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:p-3 tw:transition-colors tw:hover:border-primary/40{{ $tileHidden ? ' tw:border-dashed tw:opacity-70' : '' }}" data-dashboard-choice data-widget-key="{{ $widget['key'] }}" data-widget-label="{{ $widget['label'] }}" data-widget-span="{{ $widget['span'] }}" draggable="true">
                                        <input type="hidden" name="dashboard[order][]" value="{{ $widget['key'] }}" data-dashboard-order-input>
                                        <div class="tw:flex tw:min-w-0 tw:items-start tw:gap-1.5">
                                            <span class="tw:hidden tw:shell:inline-flex tw:cursor-grab tw:items-center tw:text-on-surface-variant tw:active:cursor-grabbing" data-dashboard-handle title="{{ __('customization.drag', ['label' => $widget['label']]) }}" aria-hidden="true">
                                                <x-ui.icon name="grip-vertical" size="sm" />
                                            </span>
                                            <x-ui.icon :name="$tileKindIcons[$widget['kind']] ?? 'list'" size="xs" class="tw:mt-0.5 tw:shrink-0 tw:text-on-surface-variant" />
                                            <span class="tw:min-w-0 tw:flex-1 tw:wrap-break-word tw:text-ui-xs tw:font-semibold tw:leading-snug">{{ $widget['label'] }}</span>
                                        </div>
                                        <x-ui.widget-skeleton :kind="$widget['kind']" />
                                        <div class="tw:mt-auto tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2.5">
                                            @if($widget['required'])
                                                <span class="tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:text-on-surface-variant">
                                                    <x-ui.icon name="lock" size="xs" />{{ __('customization.always_shown') }}
                                                </span>
                                            @else
                                                <label class="tw:flex tw:min-h-9 tw:cursor-pointer tw:items-center tw:gap-2 tw:text-ui-xs" data-dashboard-hide-fallback>
                                                    <input class="tw:h-4 tw:w-4 tw:accent-primary" type="checkbox" name="dashboard[hidden][]" value="{{ $widget['key'] }}" @checked(in_array($widget['key'], $hiddenDashboardKeys, true)) aria-label="{{ __('customization.hide', ['label' => $widget['label']]) }}" aria-describedby="dashboard-layout-help">
                                                    <span>{{ __('customization.hide_panel') }}</span>
                                                </label>
                                                <label class="tw:hidden tw:min-h-9 tw:cursor-pointer tw:items-center tw:gap-2 tw:text-ui-xs" data-dashboard-visibility-toggle>
                                                    <x-ui.switch :checked="! $tileHidden" aria-label="{{ __('customization.show', ['label' => $widget['label']]) }}" />
                                                    {{-- Narrow tiles have no room for the words; the switch keeps its accessible name. --}}
                                                    <span class="tw:hidden tw:sm:inline">{{ __('customization.dashboard_visible') }}</span>
                                                </label>
                                            @endif
                                            <div class="tw:flex tw:shrink-0 tw:items-center tw:gap-1.5">
                                                <button type="button" class="ui-button ui-focus-ring tw:inline-flex tw:h-9 tw:w-9 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:hover:bg-surface-container tw:active:bg-surface-high" data-dashboard-move="up" aria-label="{{ __('customization.move_up_label', ['label' => $widget['label']]) }}"><x-ui.icon name="arrow-up" size="sm" /></button>
                                                <button type="button" class="ui-button ui-focus-ring tw:inline-flex tw:h-9 tw:w-9 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:hover:bg-surface-container tw:active:bg-surface-high" data-dashboard-move="down" aria-label="{{ __('customization.move_down_label', ['label' => $widget['label']]) }}"><x-ui.icon name="arrow-down" size="sm" /></button>
                                            </div>
                                        </div>
                                    </li>
                                @endforeach
                            </ol>
                        </fieldset>
                        <noscript><p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.no_js') }}</p></noscript>
                    @else
                        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('customization.no_panels') }}</p>
                    @endif
                    @if($hasDashboardErrors)
                        <p id="dashboard-layout-error" class="tw:m-0 tw:text-ui-xs tw:text-error" role="alert">
                            {{ __('customization.dashboard_errors_help') }}
                        </p>
                    @endif
                    <p class="tw:sr-only" role="status" aria-live="polite" aria-atomic="true" data-dashboard-status></p>
                </div>
            </x-ui.card>

            {{-- Shortcuts ------------------------------------------------------------------------ --}}
            <x-ui.card id="quick-access" data-settings-section aria-labelledby="quick-access-title">
                <x-slot:header>
                    <div class="tw:grid tw:min-w-0 tw:flex-1 tw:gap-1">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                            <h2 id="quick-access-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('customization.sections.quick_access') }}</h2>
                            <span class="ui-tabular-nums tw:inline-flex tw:items-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-2 tw:py-0.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant" x-text="copy.quickAccessCount.replace(':count', quickAccessSelectedCount).replace(':limit', quickAccessLimit)"></span>
                        </div>
                        <p id="quick-access-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.shortcut_help') }}</p>
                        @if(auth()->user()->isSupplier() && $supplierContext === null)
                            <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-warning">{{ __('customization.choose_portal') }}</p>
                        @endif
                    </div>
                </x-slot:header>
                @if(count($quickAccessChoices))
                    <x-slot:actions>
                        <x-ui.button type="button" variant="ghost" size="sm" x-on:click="resetSection('quick_access')">
                            <x-ui.icon name="rotate-ccw" size="xs" />
                            <span>{{ __('customization.reset_section') }}</span>
                        </x-ui.button>
                    </x-slot:actions>
                @endif
                <div class="ui-density-settings-body tw:grid tw:p-0">
                    @if(count($quickAccessChoices))
                        <p class="tw:m-0 tw:inline-flex tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-error/30 tw:bg-error-container tw:px-3 tw:py-2 tw:text-ui-xs tw:font-semibold tw:text-on-error-container" x-show="quickAccessSelectedCount >= quickAccessLimit" x-cloak>
                            <x-ui.icon name="circle-alert" size="xs" />
                            <span>{{ __('customization.quick_access_limit_reached') }}</span>
                        </p>
                        <div class="tw:grid tw:grid-cols-1 tw:gap-x-5 tw:gap-y-2.5 tw:md:grid-cols-2">
                            @foreach($quickAccessChoices as $key => $choice)
                                <label class="ui-preference-option ui-focus-ring tw:flex tw:min-h-11 tw:items-center tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:px-3.5 tw:py-2 tw:text-ui-sm tw:transition-colors">
                                    <input class="tw:h-4 tw:w-4 tw:shrink-0 tw:accent-primary" type="checkbox" name="quick_access[]" value="{{ $key }}" @checked(in_array($key, $quickAccessSelection, true)) aria-describedby="quick-access-help @error('quick_access') quick-access-error @enderror" @error('quick_access') aria-invalid="true" @enderror>
                                    <x-ui.icon :name="$choice['icon']" size="sm" class="tw:shrink-0 tw:text-on-surface-variant" />
                                    <span class="tw:min-w-0 tw:flex-1">{{ $choice['label'] }}</span>
                                </label>
                            @endforeach
                        </div>
                    @else
                        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('customization.no_shortcuts') }}</p>
                    @endif
                    @error('quick_access')<p id="quick-access-error" class="tw:m-0 tw:text-ui-xs tw:text-error" role="alert">{{ $message }}</p>@enderror
                </div>
            </x-ui.card>

            <p class="tw:sr-only" role="status" aria-live="polite" aria-atomic="true" data-settings-status></p>

            <x-ui.action-bar>
                <x-slot:left>
                    <x-ui.button type="button" variant="ghost" size="sm" x-on:click="$dispatch('open-ui-dialog', 'reset-customization')">
                        <x-ui.icon name="rotate-ccw" size="xs" />
                        <span>{{ __('customization.reset_all') }}</span>
                    </x-ui.button>
                    <span class="tw:hidden tw:sm:inline-block tw:h-4 tw:w-px tw:bg-outline-variant" aria-hidden="true"></span>
                    <span class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-xs" role="status" aria-live="polite">
                        <template x-if="dirtyCount > 0">
                            <span class="tw:inline-flex tw:items-center tw:gap-1.5 tw:font-semibold tw:text-warning">
                                <span class="tw:h-2 tw:w-2 tw:rounded-full tw:bg-warning" aria-hidden="true"></span>
                                <span x-text="copy.unsaved.replace(':count', dirtyCount)"></span>
                            </span>
                        </template>
                        <template x-if="dirtyCount === 0">
                            <span class="tw:text-on-surface-variant" x-text="copy.noChanges"></span>
                        </template>
                    </span>
                </x-slot:left>
                <x-slot:right>
                    <x-ui.button type="button" variant="ghost" x-on:click="discard()" x-bind:disabled="dirtyCount === 0" disabled>
                        {{ __('customization.discard') }}
                    </x-ui.button>
                    <x-ui.button type="submit" x-bind:disabled="saveDisabled">
                        {{ __('common.actions.save') }}
                    </x-ui.button>
                </x-slot:right>
            </x-ui.action-bar>

            <x-ui.dialog
                name="reset-customization"
                :title="__('customization.reset_all_title')"
            >
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">
                    {{ __('customization.reset_all_help') }}
                </p>

                <x-slot:actions>
                    <x-ui.button
                        type="button"
                        variant="outline"
                        x-on:click="$dispatch('close-ui-dialog', 'reset-customization')"
                    >
                        {{ __('customization.keep') }}
                    </x-ui.button>
                    <x-ui.button
                        type="button"
                        variant="danger"
                        x-on:click="resetAll(); $dispatch('close-ui-dialog', 'reset-customization')"
                    >
                        {{ __('customization.reset_action') }}
                    </x-ui.button>
                </x-slot:actions>
            </x-ui.dialog>
        </form>

        {{-- Saved Table Views & Print Defaults (outside main preference form) ---------------- --}}
        <div
            x-data="{
                tableViews: @js($savedTableViews ?? []),
                printDefaults: @js($savedPrintDefaults ?? []),
                pending: null,
                busy: false,
                copy: @js([
                    'viewHelp' => __('customization.saved_views.confirm_delete_view_help', ['name' => ':name']),
                    'printHelp' => __('customization.saved_views.confirm_reset_print_help', ['name' => ':name']),
                    'viewDeleted' => __('customization.saved_views.view_deleted'),
                    'printReset' => __('customization.saved_views.print_reset'),
                    'failed' => __('customization.saved_views.delete_failed'),
                ]),
                askDelete(kind, id, label, url) {
                    this.pending = { kind, id, label, url };
                    this.$dispatch('open-ui-dialog', 'confirm-saved-view-delete');
                },
                get confirmMessage() {
                    if (!this.pending) return '';
                    const tpl = this.pending.kind === 'view' ? this.copy.viewHelp : this.copy.printHelp;
                    return tpl.replace(':name', this.pending.label);
                },
                async confirmDelete() {
                    if (!this.pending || this.busy) return;
                    this.busy = true;
                    const item = this.pending;
                    const csrf = document.querySelector('meta[name=csrf-token]')?.content || '';
                    try {
                        const res = await fetch(item.url, {
                            method: 'DELETE',
                            credentials: 'same-origin',
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
                            },
                        });
                        if (!res.ok) throw new Error('HTTP ' + res.status);
                        if (item.kind === 'view') {
                            this.tableViews = this.tableViews.filter((row) => row.id !== item.id);
                            window.AdasiToast?.success?.(this.copy.viewDeleted);
                        } else {
                            this.printDefaults = this.printDefaults.filter((row) => row.key !== item.id);
                            window.AdasiToast?.success?.(this.copy.printReset);
                        }
                        this.pending = null;
                        this.$dispatch('close-ui-dialog', 'confirm-saved-view-delete');
                    } catch {
                        window.AdasiToast?.error?.(this.copy.failed);
                    } finally {
                        this.busy = false;
                    }
                },
            }"
        >
            <x-ui.card id="saved-views" data-settings-section aria-labelledby="saved-views-title">
                <x-slot:header>
                    <h2 id="saved-views-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('customization.sections.saved_views') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('customization.sections.saved_views_help') }}</p>
                </x-slot:header>
                <div class="tw:grid tw:gap-5">
                    <section aria-labelledby="saved-table-views-heading" class="tw:grid tw:gap-2.5">
                        <div class="tw:flex tw:items-center tw:gap-2">
                            <h3 id="saved-table-views-heading" class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.saved_views.table_views_heading') }}</h3>
                            <span class="ui-tabular-nums tw:inline-flex tw:items-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-2 tw:py-0.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant" x-text="tableViews.length">{{ count($savedTableViews ?? []) }}</span>
                        </div>
                        <p x-show="tableViews.length === 0" class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('customization.saved_views.table_views_empty') }}</p>
                        <div x-show="tableViews.length > 0" class="tw:grid tw:gap-2" data-saved-table-views-list>
                            <template x-for="view in tableViews" :key="view.id">
                                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3.5 tw:py-2.5" :data-saved-table-view-row="view.id">
                                    <div class="tw:min-w-0 tw:flex-1">
                                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                            <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface" x-text="view.name"></span>
                                            <template x-if="view.is_default">
                                                <x-ui.status-chip tone="info">{{ __('customization.saved_views.default_badge') }}</x-ui.status-chip>
                                            </template>
                                            <template x-if="view.scope === 'team'">
                                                <x-ui.status-chip tone="neutral">{{ __('customization.saved_views.team_badge') }}</x-ui.status-chip>
                                            </template>
                                        </div>
                                        <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant" x-text="view.table_label"></p>
                                    </div>
                                    <x-ui.button
                                        type="button"
                                        variant="danger-outline"
                                        size="sm"
                                        x-on:click="askDelete('view', view.id, view.name, view.delete_url)"
                                    >
                                        <x-slot:leading><x-ui.icon name="trash-2" size="xs" /></x-slot:leading>
                                        {{ __('customization.saved_views.delete_view') }}
                                    </x-ui.button>
                                </div>
                            </template>
                        </div>
                    </section>

                    <section aria-labelledby="saved-print-defaults-heading" class="tw:grid tw:gap-2.5 tw:border-t tw:border-outline-variant tw:pt-5">
                        <div class="tw:flex tw:items-center tw:gap-2">
                            <h3 id="saved-print-defaults-heading" class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('customization.saved_views.print_defaults_heading') }}</h3>
                            <span class="ui-tabular-nums tw:inline-flex tw:items-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-2 tw:py-0.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant" x-text="printDefaults.length">{{ count($savedPrintDefaults ?? []) }}</span>
                        </div>
                        <p x-show="printDefaults.length === 0" class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('customization.saved_views.print_defaults_empty') }}</p>
                        <div x-show="printDefaults.length > 0" class="tw:grid tw:gap-2" data-saved-print-defaults-list>
                            <template x-for="item in printDefaults" :key="item.key">
                                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3.5 tw:py-2.5" :data-saved-print-default-row="item.key">
                                    <div class="tw:min-w-0 tw:flex-1">
                                        <div class="tw:text-ui-sm tw:font-semibold tw:text-on-surface" x-text="item.label"></div>
                                        <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant" x-text="item.summary"></p>
                                    </div>
                                    <x-ui.button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        x-on:click="askDelete('print', item.key, item.label, item.delete_url)"
                                    >
                                        <x-slot:leading><x-ui.icon name="rotate-ccw" size="xs" /></x-slot:leading>
                                        {{ __('customization.saved_views.reset_print') }}
                                    </x-ui.button>
                                </div>
                            </template>
                        </div>
                    </section>
                </div>
            </x-ui.card>

            <x-ui.dialog
                name="confirm-saved-view-delete"
                :title="__('customization.saved_views.confirm_delete_title')"
            >
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant" x-text="confirmMessage"></p>
                <x-slot:actions>
                    <x-ui.button
                        type="button"
                        variant="outline"
                        x-on:click="pending = null; $dispatch('close-ui-dialog', 'confirm-saved-view-delete')"
                    >
                        {{ __('common.actions.cancel') }}
                    </x-ui.button>
                    <x-ui.button
                        type="button"
                        variant="danger"
                        x-bind:disabled="busy"
                        x-on:click="confirmDelete()"
                    >
                        {{ __('common.actions.delete') }}
                    </x-ui.button>
                </x-slot:actions>
            </x-ui.dialog>
        </div>
    </div>
</x-account.shell>
@endsection
