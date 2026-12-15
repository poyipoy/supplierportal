<?php

namespace App\Http\Requests\Admin;

use App\Models\Menu;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\MenuAccess\MenuAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateUserMenuOverridesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'expected_version' => ['nullable', 'integer', 'min:0'],
            'overrides' => ['required', 'array', 'min:1', 'max:500'],
            'overrides.*.menu_id' => ['required', 'integer', 'distinct'],
            'overrides.*.effect' => [
                'required',
                'string',
                Rule::in([
                    UserMenuOverride::EFFECT_INHERIT,
                    UserMenuOverride::EFFECT_ALLOW,
                    UserMenuOverride::EFFECT_DENY,
                ]),
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $targetUser = $this->route('user');
                if (! $targetUser instanceof User) {
                    return;
                }

                $service = app(MenuAccessService::class);
                $profileKeys = $service->profileKeysForUser($targetUser);

                $leafMenus = $profileKeys === []
                    ? collect()
                    : Menu::query()
                        ->whereIn('profile_key', $profileKeys)
                        ->active()
                        ->where('node_type', Menu::TYPE_ITEM)
                        ->get(['id', 'profile_key', 'is_locked_for_admin'])
                        ->keyBy('id');

                foreach ((array) $this->input('overrides', []) as $index => $entry) {
                    $menuId = (int) ($entry['menu_id'] ?? 0);
                    $effect = (string) ($entry['effect'] ?? '');
                    $menu = $leafMenus->get($menuId);

                    if (! $menu instanceof Menu) {
                        $validator->errors()->add(
                            "overrides.{$index}.menu_id",
                            __('menu_access.errors.invalid_menu_for_user')
                        );

                        continue;
                    }

                    if ($targetUser->isAdmin()
                        && $menu->is_locked_for_admin
                        && $effect === UserMenuOverride::EFFECT_DENY) {
                        $validator->errors()->add(
                            "overrides.{$index}.effect",
                            __('menu_access.errors.admin_lockout_forbidden')
                        );
                    }
                }
            },
        ];
    }

    /**
     * @return array<int, string>
     */
    public function overrideMap(): array
    {
        $map = [];
        foreach ((array) $this->validated('overrides', []) as $entry) {
            $map[(int) $entry['menu_id']] = (string) $entry['effect'];
        }

        return $map;
    }
}
