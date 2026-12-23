<section>
    <p id="logout_other_devices_help" class="tw:m-0 tw:mb-4 tw:text-ui-sm tw:text-on-surface-variant">{{ __('security.logout_help') }}</p>

    <form method="POST" action="{{ route('profile.logout-other-devices') }}">
        @csrf

        <div class="tw:grid tw:gap-1.5 tw:mb-4">
            <label for="logout_other_devices_password" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('security.current_password') }}</label>
            <input id="logout_other_devices_password" name="password" type="password"
                class="ui-input tw:h-10 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:px-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary {{ $errors->logoutOtherDevices->has('password') ? 'tw:border-error' : 'tw:border-outline-strong' }}"
                autocomplete="current-password" maxlength="255"
                aria-describedby="logout_other_devices_help{{ $errors->logoutOtherDevices->has('password') ? ' logout_other_devices_password_error' : '' }}"
                aria-invalid="{{ $errors->logoutOtherDevices->has('password') ? 'true' : 'false' }}" required>
            @error('password', 'logoutOtherDevices')<p id="logout_other_devices_password_error" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>@enderror
        </div>

        <div class="tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
            <x-ui.button type="button" variant="outline" x-on:click="$dispatch('close-ui-dialog', 'logout-other-devices')">
                {{ __('common.actions.cancel') }}
            </x-ui.button>
            <x-ui.button type="submit" variant="danger">
                <x-slot:leading><x-ui.icon name="log-out" size="xs" /></x-slot:leading>
                {{ __('security.logout_devices') }}
            </x-ui.button>
        </div>
    </form>
</section>
