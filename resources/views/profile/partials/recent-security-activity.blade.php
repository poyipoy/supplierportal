<section aria-labelledby="security-activity-title">
    @if($recentSecurityActivity->isEmpty())
        <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('security.no_recent_activity') }}</p>
    @else
        <div class="tw:grid tw:gap-2">
            @foreach($recentSecurityActivity as $activity)
                @php
                    $eventKey = 'security.audit_events.'.$activity->event;
                    $eventLabel = \Illuminate\Support\Facades\Lang::has($eventKey)
                        ? __($eventKey)
                        : __('security.audit_events.unknown');
                    $deviceLabel = \App\Services\Auth\KnownDeviceService::deviceLabel($activity->user_agent);
                    $isWarningEvent = in_array($activity->event, ['login_failed', 'new_device_login', 'mfa_disabled', 'mfa_admin_reset', 'concurrent_session_limit_enforced'], true);
                @endphp
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:px-3 tw:py-2.5">
                    <div class="tw:flex tw:min-w-0 tw:items-start tw:gap-2.5">
                        <x-ui.icon
                            :name="$isWarningEvent ? 'shield-alert' : 'history'"
                            size="sm"
                            @class(['tw:mt-0.5 tw:shrink-0', 'tw:text-warning' => $isWarningEvent, 'tw:text-on-surface-variant' => ! $isWarningEvent])
                        />
                        <div class="tw:min-w-0 tw:wrap-break-word">
                            <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $eventLabel }}</p>
                            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                                {{ $deviceLabel }} &middot; {{ $activity->ip_address ?: __('security.unknown_ip') }}
                            </p>
                        </div>
                    </div>
                    <time
                        datetime="{{ $activity->created_at?->toIso8601String() }}"
                        class="tw:shrink-0 tw:text-ui-xs tw:tabular-nums tw:text-on-surface-variant"
                    >
                        {{ $activity->created_at ? $regionalFormatter->timestamp($activity->created_at) : '-' }}
                    </time>
                </div>
            @endforeach
        </div>
    @endif
</section>
