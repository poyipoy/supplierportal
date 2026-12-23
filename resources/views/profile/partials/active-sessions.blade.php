<section id="active-sessions" aria-labelledby="security-active-sessions-title" tabindex="-1" class="ui-focus-ring tw:scroll-mt-20">
    <p class="tw:m-0 tw:mb-4 tw:text-ui-xs tw:text-on-surface-variant">
        {{ __('security.sessions_help', ['count' => config('auth_security.session.max_concurrent_sessions', 3)]) }}
    </p>

    <div class="tw:grid tw:gap-2">
        @forelse ($activeSessions as $activeSession)
            @php
                $sessionDeviceLabel = $activeSession->device_label ?? \App\Services\Auth\KnownDeviceService::deviceLabel($activeSession->user_agent ?? null);
                $rawSessionUa = trim((string) ($activeSession->user_agent ?? ''));
            @endphp
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3 tw:py-2.5">
                <div class="tw:flex tw:min-w-0 tw:items-start tw:gap-2.5">
                    <x-ui.icon name="monitor" size="sm" class="tw:mt-0.5 tw:shrink-0 tw:text-on-surface-variant" />
                    <div class="tw:min-w-0 tw:wrap-break-word">
                        <p class="tw:m-0 tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            <span @if($rawSessionUa !== '' && $rawSessionUa !== $sessionDeviceLabel) data-ui-tooltip="{{ $rawSessionUa }}" @endif>{{ $sessionDeviceLabel }}</span>
                            @if ($activeSession->is_current)
                                <x-ui.status-chip tone="info">{{ __('security.this_device') }}</x-ui.status-chip>
                            @endif
                        </p>
                        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                            {{ $activeSession->ip_address ?: __('security.unknown_ip') }} &middot; {{ __('security.last_active', ['time' => $activeSession->last_active_at->locale(app()->getLocale())->diffForHumans()]) }}
                        </p>
                    </div>
                </div>

                @unless ($activeSession->is_current)
                    @php $sessionDialogName = 'confirm-revoke-session-'.$loop->index; @endphp
                    <form id="revoke-session-form-{{ $loop->index }}" method="POST" action="{{ route('profile.sessions.revoke') }}" class="tw:m-0">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="session_token" value="{{ $activeSession->revocation_token }}">
                        <x-ui.button
                            type="button"
                            variant="danger-outline"
                            size="sm"
                            x-on:click="$dispatch('open-ui-dialog', '{{ $sessionDialogName }}')"
                        >
                            <x-slot:leading><x-ui.icon name="log-out" size="xs" /></x-slot:leading>
                            {{ __('security.sign_out') }}
                        </x-ui.button>
                    </form>
                    <x-ui.dialog
                        :name="$sessionDialogName"
                        :title="__('security.confirm_sign_out_title')"
                    >
                        <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">
                            {{ __('security.confirm_sign_out_help', ['device' => $sessionDeviceLabel]) }}
                        </p>
                        <x-slot:actions>
                            <x-ui.button type="button" variant="outline" x-on:click="$dispatch('close-ui-dialog', '{{ $sessionDialogName }}')">
                                {{ __('common.actions.cancel') }}
                            </x-ui.button>
                            <x-ui.button type="submit" form="revoke-session-form-{{ $loop->index }}" variant="danger">
                                {{ __('security.sign_out') }}
                            </x-ui.button>
                        </x-slot:actions>
                    </x-ui.dialog>
                @endunless
            </div>
        @empty
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('security.no_sessions') }}</p>
        @endforelse
    </div>
</section>
