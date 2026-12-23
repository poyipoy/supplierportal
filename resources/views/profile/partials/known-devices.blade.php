<section id="known-devices" aria-labelledby="security-known-devices-title" tabindex="-1" class="ui-focus-ring tw:scroll-mt-20">
    <p class="tw:m-0 tw:mb-4 tw:text-ui-xs tw:text-on-surface-variant">
        {{ __('security.known_devices_help') }}
    </p>

    <div class="tw:grid tw:gap-2">
        @forelse ($knownDevices as $device)
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3 tw:py-2.5">
                <div class="tw:flex tw:min-w-0 tw:items-start tw:gap-2.5">
                    <x-ui.icon name="laptop" size="sm" class="tw:mt-0.5 tw:shrink-0 tw:text-on-surface-variant" />
                    <div class="tw:min-w-0 tw:wrap-break-word">
                        <p class="tw:m-0 tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            <span>{{ $device->device_label }}</span>
                            @if ($device->is_current)
                                <x-ui.status-chip tone="info">{{ __('security.this_device') }}</x-ui.status-chip>
                            @endif
                        </p>
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                            {{ $device->last_ip_address ?: __('security.unknown_ip') }}
                            &middot; {{ __('security.last_active', ['time' => $device->last_seen_at->locale(app()->getLocale())->diffForHumans()]) }}
                            &middot; {{ __('security.first_seen', ['time' => $device->first_seen_at->locale(app()->getLocale())->diffForHumans()]) }}
                        </p>
                    </div>
                </div>

                @unless ($device->is_current)
                    @php $deviceDialogName = 'confirm-revoke-device-'.$loop->index; @endphp
                    <form id="revoke-device-form-{{ $loop->index }}" method="POST" action="{{ route('profile.known-devices.revoke') }}" class="tw:m-0">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="device_token" value="{{ $device->revocation_token }}">
                        <x-ui.button
                            type="button"
                            variant="danger-outline"
                            size="sm"
                            x-on:click="$dispatch('open-ui-dialog', '{{ $deviceDialogName }}')"
                        >
                            <x-slot:leading><x-ui.icon name="trash-2" size="xs" /></x-slot:leading>
                            {{ __('security.remove_device') }}
                        </x-ui.button>
                    </form>
                    <x-ui.dialog
                        :name="$deviceDialogName"
                        :title="__('security.confirm_remove_device_title')"
                    >
                        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">
                            {{ __('security.confirm_remove_device_help', ['device' => $device->device_label]) }}
                        </p>
                        <x-slot:actions>
                            <x-ui.button type="button" variant="outline" x-on:click="$dispatch('close-ui-dialog', '{{ $deviceDialogName }}')">
                                {{ __('common.actions.cancel') }}
                            </x-ui.button>
                            <x-ui.button type="submit" form="revoke-device-form-{{ $loop->index }}" variant="danger">
                                {{ __('security.remove_device') }}
                            </x-ui.button>
                        </x-slot:actions>
                    </x-ui.dialog>
                @endunless
            </div>
        @empty
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('security.no_known_devices') }}</p>
        @endforelse
    </div>
</section>

