<?php

namespace App\Support\Ui;

use App\Models\User;

final class AccountNavigation
{
    /**
     * Canonical account navigation items shared by the topbar user dropdown
     * and the <x-account.shell> rail so labels, icons, and active state never drift.
     *
     * @return array<string, array{
     *     key: string,
     *     route: string,
     *     label: string,
     *     icon: string,
     *     active: bool,
     *     top_level: bool,
     *     attention: bool,
     * }>
     */
    public static function items(?User $user = null): array
    {
        $mustChangePassword = (bool) $user?->must_change_password;

        return [
            'profile' => [
                'key' => 'profile',
                'route' => 'profile.edit',
                'label' => __('navigation.profile'),
                'icon' => 'user',
                'active' => request()->routeIs('profile.edit'),
                'top_level' => false,
                'attention' => false,
            ],
            'security' => [
                'key' => 'security',
                'route' => 'profile.security',
                'label' => __('navigation.security'),
                'icon' => $mustChangePassword ? 'shield-alert' : 'shield',
                'active' => request()->routeIs('profile.security', 'profile.two-factor.*'),
                'top_level' => true,
                'attention' => $mustChangePassword,
            ],
            'notifications' => [
                'key' => 'notifications',
                'route' => 'profile.notifications',
                'label' => __('navigation.notification_settings'),
                'icon' => 'bell-ring',
                'active' => request()->routeIs('profile.notifications'),
                'top_level' => false,
                'attention' => false,
            ],
            'customization' => [
                'key' => 'customization',
                'route' => 'profile.customization',
                'label' => __('navigation.customization'),
                'icon' => 'sliders-horizontal',
                'active' => request()->routeIs('profile.customization'),
                'top_level' => false,
                'attention' => false,
            ],
        ];
    }
}
