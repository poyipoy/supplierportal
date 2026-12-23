<section>
    @if ($user->hasTwoFactorAuthentication())
        <x-ui.alert tone="success" :title="__('security.two_factor_enabled')" class="tw:mb-4">
            <p class="tw:m-0 tw:text-ui-xs">{{ __('security.two_factor_enabled_help') }}</p>
            @if(($recoveryCodesRemaining ?? null) !== null)
                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold">
                    {{ $recoveryCodesRemaining <= 2 ? __('security.recovery_codes_low', ['count' => $recoveryCodesRemaining]) : __('security.recovery_codes_remaining', ['count' => $recoveryCodesRemaining]) }}
                </p>
            @endif
        </x-ui.alert>

        <form method="POST" action="{{ route('profile.two-factor.recovery-codes') }}" class="tw:mb-5">
            @csrf
            <div class="tw:grid tw:gap-1.5 tw:mb-3 tw:md:max-w-md">
                <label for="regenerate_recovery_codes_code" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('security.authentication_code') }}</label>
                <p id="regenerate_recovery_codes_help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('security.regenerate_codes_help') }}</p>
                <input id="regenerate_recovery_codes_code" name="code" type="text" inputmode="numeric" pattern="[0-9]*"
                    class="ui-input tw:h-10 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:px-3 tw:font-mono tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary {{ $errors->regenerateRecoveryCodes->has('code') ? 'tw:border-error' : 'tw:border-outline-strong' }}"
                    autocomplete="one-time-code" maxlength="6"
                    aria-describedby="regenerate_recovery_codes_help{{ $errors->regenerateRecoveryCodes->has('code') ? ' regenerate_recovery_codes_code_error' : '' }}"
                    aria-invalid="{{ $errors->regenerateRecoveryCodes->has('code') ? 'true' : 'false' }}" required>
                @error('code', 'regenerateRecoveryCodes')<p id="regenerate_recovery_codes_code_error" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <x-ui.button type="submit" variant="outline" size="sm">
                <x-slot:leading><x-ui.icon name="refresh-cw" size="xs" /></x-slot:leading>
                {{ __('security.regenerate_codes') }}
            </x-ui.button>
        </form>

        <div class="tw:border-t tw:border-outline-variant tw:pt-4">
            <p id="disable_two_factor_help" class="tw:m-0 tw:mb-3 tw:text-ui-xs tw:text-on-surface-variant">{{ __('security.disable_help') }}</p>
            <form id="disable-two-factor-form" method="POST" action="{{ route('profile.two-factor.destroy') }}">
                @csrf
                @method('DELETE')

                <div class="tw:grid tw:gap-1.5 tw:mb-4 tw:md:max-w-md">
                    <label for="disable_two_factor_code" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('security.code') }}</label>
                    <input id="disable_two_factor_code" name="code" type="text"
                        class="ui-input tw:h-10 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:px-3 tw:font-mono tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary {{ $errors->disableTwoFactor->has('code') ? 'tw:border-error' : 'tw:border-outline-strong' }}"
                        autocomplete="one-time-code" maxlength="32"
                        aria-describedby="disable_two_factor_help{{ $errors->disableTwoFactor->has('code') ? ' disable_two_factor_code_error' : '' }}"
                        aria-invalid="{{ $errors->disableTwoFactor->has('code') ? 'true' : 'false' }}" required>
                    @error('code', 'disableTwoFactor')<p id="disable_two_factor_code_error" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>@enderror
                </div>
                <x-ui.button
                    type="button"
                    variant="danger-outline"
                    size="sm"
                    x-on:click="if (document.getElementById('disable-two-factor-form')?.reportValidity()) { $dispatch('open-ui-dialog', 'confirm-disable-two-factor'); }"
                >
                    <x-slot:leading><x-ui.icon name="shield-x" size="xs" /></x-slot:leading>
                    {{ __('security.disable') }}
                </x-ui.button>
            </form>

            <x-ui.dialog
                name="confirm-disable-two-factor"
                :title="__('security.confirm_disable_2fa_title')"
            >
                <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('security.confirm_disable_2fa_help') }}</p>
                <x-slot:actions>
                    <x-ui.button type="button" variant="outline" x-on:click="$dispatch('close-ui-dialog', 'confirm-disable-two-factor')">
                        {{ __('common.actions.cancel') }}
                    </x-ui.button>
                    <x-ui.button type="submit" form="disable-two-factor-form" variant="danger">
                        {{ __('security.disable') }}
                    </x-ui.button>
                </x-slot:actions>
            </x-ui.dialog>
        </div>
    @else
        <x-ui.alert tone="info" :title="__('security.not_enabled')" class="tw:mb-4">
            <p class="tw:m-0 tw:text-ui-xs">{{ __('security.add_code') }}</p>
        </x-ui.alert>

        <form method="POST" action="{{ route('profile.two-factor.start') }}">
            @csrf
            <x-ui.button type="submit">
                <x-slot:leading><x-ui.icon name="scan-qr-code" size="sm" /></x-slot:leading>
                {{ __('security.setup') }}
            </x-ui.button>
        </form>
    @endif
</section>
