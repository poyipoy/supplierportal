@extends('layouts.app')

@section('title', __('security.page_title'))
@section('page-title', __('navigation.security'))

@section('content')
@php
    $securitySectionNav = [
        'security-password' => __('security.change_password'),
        'security-two-factor' => __('security.two_factor'),
        'active-sessions' => __('security.active_sessions'),
        'known-devices' => __('security.known_devices'),
        'security-activity' => __('security.recent_activity'),
    ];
    $maxSessions = (int) config('auth_security.session.max_concurrent_sessions', 3);
    $activeSessionCount = $activeSessions->count();
    $hasTwoFactor = $user->hasTwoFactorAuthentication();
@endphp
<x-account.shell active="security">
    <x-slot:sections>
        @foreach($securitySectionNav as $sectionId => $sectionLabel)
            <li>
                <a href="#{{ $sectionId }}" class="ui-focus-ring tw:flex tw:min-h-8 tw:items-center tw:rounded-ui-sm tw:ps-7 tw:pe-2.5 tw:py-1.5 tw:text-ui-xs tw:text-on-surface-variant tw:no-underline tw:transition-colors tw:hover:bg-surface-container tw:hover:text-on-surface">
                    <span class="tw:truncate">{{ $sectionLabel }}</span>
                </a>
            </li>
        @endforeach
    </x-slot:sections>
    <x-slot:mobileSections>
        @foreach($securitySectionNav as $sectionId => $sectionLabel)
            <a href="#{{ $sectionId }}" class="ui-focus-ring tw:flex tw:min-h-[2.5rem] tw:pointer-coarse:min-h-[3rem] tw:shrink-0 tw:whitespace-nowrap tw:items-center tw:border-0 tw:border-b-[2.5px] tw:border-solid tw:border-transparent tw:px-[0.875rem] tw:py-[0.375rem] tw:text-[0.875rem] tw:leading-tight tw:font-semibold tw:text-on-surface-variant tw:no-underline tw:transition-colors tw:hover:text-on-surface">
                {{ $sectionLabel }}
            </a>
        @endforeach
    </x-slot:mobileSections>

    <div class="tw:grid tw:gap-6">
        @if($user->must_change_password)
            <x-ui.alert tone="warning" band>{{ __('finance_controls.password_required') }}</x-ui.alert>
        @endif
        <x-ui.page-header
            :title="__('navigation.security')"
            :description="__('security.description')"
        />

        {{-- Calm 3-column security posture strip --}}
        <section aria-label="{{ __('security.posture_label') }}" class="tw:grid tw:grid-cols-1 tw:gap-3 tw:sm:grid-cols-3">
            <a href="#security-password" class="ui-focus-ring tw:flex tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3.5 tw:py-3 tw:no-underline tw:transition-colors tw:hover:bg-surface-container">
                <div class="tw:min-w-0">
                    <div class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('security.posture_password') }}</div>
                    <div class="tw:mt-1">
                        <x-ui.status-chip :tone="$user->must_change_password ? 'warning' : 'success'">
                            {{ $user->must_change_password ? __('security.posture_password_required') : __('security.posture_password_ok') }}
                        </x-ui.status-chip>
                    </div>
                </div>
                <x-ui.icon :name="$user->must_change_password ? 'shield-alert' : 'key'" size="sm" @class(['tw:shrink-0', 'tw:text-warning' => $user->must_change_password, 'tw:text-on-surface-variant' => ! $user->must_change_password]) />
            </a>

            <a href="#security-two-factor" class="ui-focus-ring tw:flex tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3.5 tw:py-3 tw:no-underline tw:transition-colors tw:hover:bg-surface-container">
                <div class="tw:min-w-0">
                    <div class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('security.posture_two_factor') }}</div>
                    <div class="tw:mt-1 tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                        <x-ui.status-chip :tone="$hasTwoFactor ? 'success' : 'neutral'">
                            {{ $hasTwoFactor ? __('security.posture_two_factor_on') : __('security.posture_two_factor_off') }}
                        </x-ui.status-chip>
                        @if($hasTwoFactor && $recoveryCodesRemaining !== null)
                            <span class="tw:text-ui-xs tw:tabular-nums {{ $recoveryCodesRemaining <= 2 ? 'tw:font-semibold tw:text-warning' : 'tw:text-on-surface-variant' }}">
                                {{ __('security.recovery_codes_remaining', ['count' => $recoveryCodesRemaining]) }}
                            </span>
                        @endif
                    </div>
                </div>
                <x-ui.icon :name="$hasTwoFactor ? 'shield-check' : 'shield'" size="sm" @class(['tw:shrink-0', 'tw:text-success' => $hasTwoFactor, 'tw:text-on-surface-variant' => ! $hasTwoFactor]) />
            </a>

            <a href="#active-sessions" class="ui-focus-ring tw:flex tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3.5 tw:py-3 tw:no-underline tw:transition-colors tw:hover:bg-surface-container">
                <div class="tw:min-w-0">
                    <div class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('security.posture_sessions') }}</div>
                    <div class="tw:mt-1 tw:text-ui-sm tw:font-semibold tw:tabular-nums tw:text-on-surface">
                        {{ __('security.posture_sessions_count', ['active' => $activeSessionCount, 'max' => $maxSessions]) }}
                    </div>
                </div>
                <x-ui.icon name="monitor" size="sm" class="tw:shrink-0 tw:text-on-surface-variant" />
            </a>
        </section>

        <x-ui.card id="security-password" class="tw:scroll-mt-20" aria-labelledby="security-password-title">
            <x-slot:header>
                <h2 id="security-password-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.change_password') }}</h2>
            </x-slot:header>
            @include('profile.partials.update-password-form')
        </x-ui.card>

        <x-ui.card id="security-two-factor" class="tw:scroll-mt-20" aria-labelledby="security-two-factor-title">
            <x-slot:header>
                <h2 id="security-two-factor-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.two_factor') }}</h2>
            </x-slot:header>
            @include('profile.partials.two-factor-authentication-form')
        </x-ui.card>

        <x-ui.card aria-labelledby="security-active-sessions-title">
            <x-slot:header>
                <h2 id="security-active-sessions-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.active_sessions') }}</h2>
            </x-slot:header>
            <x-slot:actions>
                <x-ui.button
                    type="button"
                    variant="outline"
                    size="sm"
                    x-on:click="$dispatch('open-ui-dialog', 'logout-other-devices')"
                >
                    <x-slot:leading><x-ui.icon name="log-out" size="xs" /></x-slot:leading>
                    {{ __('security.logout_devices') }}
                </x-ui.button>
            </x-slot:actions>
            @include('profile.partials.active-sessions')
        </x-ui.card>

        <x-ui.card aria-labelledby="security-known-devices-title">
            <x-slot:header>
                <h2 id="security-known-devices-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.known_devices') }}</h2>
            </x-slot:header>
            @include('profile.partials.known-devices')
        </x-ui.card>

        <x-ui.card id="security-activity" class="tw:scroll-mt-20" aria-labelledby="security-activity-title">
            <x-slot:header>
                <h2 id="security-activity-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.recent_activity') }}</h2>
                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('security.recent_activity_help') }}</p>
            </x-slot:header>
            @include('profile.partials.recent-security-activity')
        </x-ui.card>

        <x-ui.dialog
            name="logout-other-devices"
            :title="__('security.logout_devices')"
            :show="$errors->logoutOtherDevices->any()"
        >
            @include('profile.partials.logout-other-devices-form')
        </x-ui.dialog>
    </div>
</x-account.shell>
@endsection
