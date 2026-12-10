@extends('layouts.app')

@section('title', __('security.page_title'))
@section('page-title', __('navigation.security'))

@section('content')
<x-account.shell active="security">
    <div class="tw:grid tw:gap-6">
        @if($user->must_change_password)
            <x-ui.alert tone="warning" band>{{ __('finance_controls.password_required') }}</x-ui.alert>
        @endif
        <x-ui.page-header
            :title="__('navigation.security')"
            :description="__('security.description')"
        />

        <x-ui.card aria-labelledby="security-password-title">
            <x-slot:header>
                <h2 id="security-password-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.change_password') }}</h2>
            </x-slot:header>
            @include('profile.partials.update-password-form')
        </x-ui.card>

        <x-ui.card aria-labelledby="security-two-factor-title">
            <x-slot:header>
                <h2 id="security-two-factor-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.two_factor') }}</h2>
            </x-slot:header>
            @include('profile.partials.two-factor-authentication-form')
        </x-ui.card>

        <x-ui.card aria-labelledby="security-active-sessions-title">
            <x-slot:header>
                <h2 id="security-active-sessions-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.active_sessions') }}</h2>
            </x-slot:header>
            @include('profile.partials.active-sessions')
        </x-ui.card>

        <x-ui.card aria-labelledby="security-known-devices-title">
            <x-slot:header>
                <h2 id="security-known-devices-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.known_devices') }}</h2>
            </x-slot:header>
            @include('profile.partials.known-devices')
        </x-ui.card>

        <x-ui.card aria-labelledby="security-logout-other-devices-title">
            <x-slot:header>
                <h2 id="security-logout-other-devices-title" class="tw:m-0 tw:text-ui-base tw:font-semibold">{{ __('security.logout_devices') }}</h2>
            </x-slot:header>
            @include('profile.partials.logout-other-devices-form')
        </x-ui.card>
    </div>
</x-account.shell>
@endsection
