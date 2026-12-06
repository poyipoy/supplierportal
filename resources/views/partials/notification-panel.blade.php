@php
    $allCategoryKey = \App\Support\NotificationCategory::ALL;
    $unreadTotal = (int) ($navbarNotificationCounts[$allCategoryKey] ?? 0);
    $unreadLabels = __('js.notification.unread_count');
    $unreadSummary = $unreadTotal === 0
        ? $unreadLabels['zero']
        : str_replace(':count', (string) $unreadTotal, $unreadTotal === 1 ? $unreadLabels['one'] : $unreadLabels['other']);
    $formatter = $regionalFormatter ?? app(\App\Services\RegionalDisplayFormatter::class);
    $todayKey = \App\Support\BusinessTime::today()->toDateString();
    $yesterdayKey = \App\Support\BusinessTime::today()->subDay()->toDateString();
    $groupLabels = [
        'today' => __('common.notification.group_today'),
        'yesterday' => __('common.notification.group_yesterday'),
        'earlier' => __('common.notification.group_earlier'),
    ];
    $dayGroup = function ($notif) use ($todayKey, $yesterdayKey): string {
        $day = \App\Support\BusinessTime::toBusiness($notif->created_at)->toDateString();

        return match ($day) {
            $todayKey => 'today',
            $yesterdayKey => 'yesterday',
            default => 'earlier',
        };
    };
@endphp
<div class="notification-panel">
    <div class="notification-menu" role="tablist" aria-orientation="vertical" aria-label="{{ __('common.notification.categories') }}">
        <div class="notification-menu-heading" aria-hidden="true">
            <x-ui.icon name="layers" class="tw:me-1" />{{ __('common.fields.category') }}
        </div>
        @foreach($notificationCategories as $key => $category)
            @php
                $catUnread = (int) ($navbarNotificationCounts[$key] ?? 0);
                $catTotal = (int) ($navbarNotificationTotals[$key] ?? 0);
            @endphp
            <button class="notification-tab {{ $loop->first ? 'active' : '' }}"
                id="notif-tab-{{ $key }}"
                data-ui-tab
                data-ui-tab-target="#notif-pane-{{ $key }}"
                data-notification-category="{{ $key }}"
                data-notification-category-title="{{ $key === $allCategoryKey ? __('common.notification.title') : $category['label'] }}"
                data-notification-mark-label="{{ $key === $allCategoryKey ? __('common.notification.mark_all') : __('common.notification.mark_category', ['category' => $category['short_label']]) }}"
                data-ui-tooltip="{{ $category['label'] }}"
                data-ui-tooltip-when="overflow"
                type="button"
                role="tab"
                aria-controls="notif-pane-{{ $key }}"
                @unless($loop->first) tabindex="-1" @endunless
                aria-selected="{{ $loop->first ? 'true' : 'false' }}">
                <span class="notification-tab__lead">
                    <x-ui.icon :name="$category['icon']" class="tw:shrink-0" />
                    <span class="notification-tab__label" data-ui-tooltip-measure>{{ $category['short_label'] }}</span>
                </span>
                <span class="notification-tab__count ui-tabular-nums"
                    data-notification-category-count="{{ $key }}"
                    data-notification-unread-count="{{ $catUnread }}"
                    data-notification-has-unread="{{ $catUnread > 0 ? '1' : '0' }}"
                    data-notification-total="{{ $catTotal }}">{{ $catUnread > 0 ? $catUnread : $catTotal }}</span>
            </button>
        @endforeach
    </div>
    <div class="notification-list-pane">
        <div class="notification-list-header">
            <div class="tw:min-w-0">
                <h2 class="notification-list-title" id="notification-panel-title" data-notification-active-title>{{ __('common.notification.title') }}</h2>
                <p class="notification-list-summary ui-tabular-nums" data-notification-unread-summary aria-live="polite">{{ $unreadSummary }}</p>
            </div>
            <div class="notification-list-controls">
                <label class="notification-filter" for="notificationUnreadFilter">
                    <input id="notificationUnreadFilter" type="checkbox" class="notification-filter__input" data-notification-unread-filter>
                    <span>{{ __('common.notification.unread_only') }}</span>
                </label>
                <a href="{{ route('profile.notifications') }}"
                    class="notification-icon-action ui-focus-ring"
                    aria-label="{{ __('common.notification.settings') }}"
                    data-ui-tooltip="{{ __('common.notification.settings') }}"
                    data-ui-tooltip-placement="bottom">
                    <x-ui.icon name="settings" />
                </a>
                <button type="button"
                    class="notification-icon-action ui-focus-ring"
                    data-notification-close
                    aria-label="{{ __('common.panel.close') }}"
                    data-ui-tooltip="{{ __('common.panel.close') }}"
                    data-ui-tooltip-placement="bottom">
                    <x-ui.icon name="x" />
                </button>
            </div>
        </div>
        <div class="notification-list">
            @foreach($notificationCategories as $key => $category)
                @php $paneItems = collect($navbarNotificationGroups[$key] ?? []); @endphp
                <div class="tab-pane {{ $loop->first ? 'active' : '' }}"
                    id="notif-pane-{{ $key }}"
                    role="tabpanel"
                    aria-labelledby="notif-tab-{{ $key }}"
                    @unless($loop->first) hidden @endunless>
                    @if($paneItems->isEmpty())
                        <div class="notification-empty-state" data-notification-empty>
                            <x-ui.icon :name="$category['icon']" size="lg" class="notification-empty-state__icon" />
                            <div class="notification-empty-state__title">{{ __('common.notification.empty_category', ['category' => mb_strtolower($category['label'])]) }}</div>
                            <div class="notification-empty-state__desc">{{ $category['description'] }}</div>
                        </div>
                    @else
                        @foreach($paneItems->groupBy($dayGroup) as $groupKey => $groupItems)
                            <section class="notification-group" data-notification-group="{{ $groupKey }}" aria-labelledby="notif-group-{{ $key }}-{{ $groupKey }}">
                                <h3 class="notification-group-heading" id="notif-group-{{ $key }}-{{ $groupKey }}">{{ $groupLabels[$groupKey] }}</h3>
                                <ul class="notification-group-list" role="list">
                                    @foreach($groupItems as $notif)
                                        @php
                                            $notifCategoryKey = \App\Support\NotificationCategory::key($notif);
                                            $notifCategory = $notificationCategories[$notifCategoryKey] ?? $notificationCategories[\App\Support\NotificationCategory::OTHER];
                                            $notifTitle = $notif->data['title'] ?? __('common.notification.title');
                                            $notifUnread = ! $notif->read_at;
                                            $formattedTimestamp = $formatter->timestamp($notif->created_at);
                                        @endphp
                                        <li class="notification-item"
                                            data-notification-item
                                            data-notification-category="{{ $notifCategoryKey }}"
                                            data-notification-unread="{{ $notifUnread ? '1' : '0' }}"
                                            data-notification-id="{{ $notif->id }}">
                                            <button type="button"
                                                class="notification-item__main ui-focus-ring"
                                                data-notification-read-url="{{ route('notifications.read', $notif->id) }}"
                                                data-notification-id="{{ $notif->id }}">
                                                <x-ui.icon :name="$notif->data['icon'] ?? $notifCategory['icon']" size="lg" class="notification-item__icon" />
                                                <span class="notification-item__body">
                                                    <span class="notification-item__title">
                                                        @if($notifUnread)
                                                            <span class="notification-item__dot" aria-hidden="true" data-notification-new-badge></span>
                                                            <span class="tw:sr-only" data-notification-new-badge>{{ __('common.states.new') }}:</span>
                                                        @endif
                                                        {{ $notifTitle }}
                                                    </span>
                                                    <span class="notification-item__message">{{ $notif->data['message'] ?? '-' }}</span>
                                                    <span class="notification-item__meta">
                                                        @if($key === $allCategoryKey)
                                                            <span class="tw:inline-flex tw:items-center tw:gap-1"><x-ui.icon :name="$notifCategory['icon']" />{{ $notifCategory['label'] }}</span>
                                                            <span aria-hidden="true">&middot;</span>
                                                        @endif
                                                        @if($groupKey === 'earlier')
                                                            <time class="ui-tabular-nums" datetime="{{ $notif->created_at->toIso8601String() }}">{{ $formattedTimestamp }}</time>
                                                        @else
                                                            <time datetime="{{ $notif->created_at->toIso8601String() }}" data-ui-tooltip="{{ $formattedTimestamp }}" data-ui-tooltip-placement="top">{{ $notif->created_at->locale(app()->getLocale())->diffForHumans() }}</time>
                                                        @endif
                                                    </span>
                                                </span>
                                            </button>
                                            @if($notifUnread)
                                                <button type="button"
                                                    class="notification-item__mark ui-focus-ring"
                                                    data-notification-mark-one
                                                    data-notification-mark-url="{{ route('notifications.read', $notif->id) }}"
                                                    aria-label="{{ __('common.notification.mark_one') }}: {{ $notifTitle }}"
                                                    data-ui-tooltip="{{ __('common.notification.mark_one') }}"
                                                    data-ui-tooltip-placement="left">
                                                    <x-ui.icon name="check" />
                                                </button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endforeach
                        <div class="notification-unread-empty" data-notification-unread-empty>
                            <x-ui.icon name="check-check" size="lg" class="notification-empty-state__icon" />
                            <div class="notification-empty-state__title">{{ __('common.notification.empty_unread') }}</div>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
        <div class="notification-list-footer">
            <form action="{{ route('notifications.mark-all-read') }}" method="POST" class="tw:flex-1" data-notification-mark-form data-managed-submit>
                @csrf
                <input type="hidden" name="category" value="{{ $allCategoryKey }}" data-notification-category-input>
                <x-ui.button type="submit" variant="outline" size="sm" class="tw:w-full" :disabled="$unreadTotal === 0" data-notification-mark-button>{{ __('common.notification.mark_all') }}</x-ui.button>
            </form>
        </div>
    </div>
</div>
