<?php

namespace App\Http\Requests\Admin;

use App\Models\Menu;
use App\Services\MenuAccess\MenuAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateRoleMenuPermissionsRequest extends FormRequest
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
            'permissions' => ['required', 'array', 'min:1', 'max:500'],
            'permissions.*.menu_id' => ['required', 'integer', 'distinct'],
            'permissions.*.can_access' => ['required', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $profileKey = (string) $this->route('profileKey');
                $service = app(MenuAccessService::class);

                if (! $service->isValidProfileKey($profileKey)) {
                    $validator->errors()->add('profile_key', __('menu_access.errors.invalid_profile'));

                    return;
                }

                $leafMenus = Menu::query()
                    ->forProfile($profileKey)
                    ->active()
                    ->where('node_type', Menu::TYPE_ITEM)
                    ->get(['id', 'is_locked_for_admin'])
                    ->keyBy('id');

                foreach ((array) $this->input('permissions', []) as $index => $entry) {
                    $menuId = (int) ($entry['menu_id'] ?? 0);
                    $canAccess = filter_var($entry['can_access'] ?? false, FILTER_VALIDATE_BOOLEAN);
                    $menu = $leafMenus->get($menuId);

                    if (! $menu instanceof Menu) {
                        $validator->errors()->add(
                            "permissions.{$index}.menu_id",
                            __('menu_access.errors.invalid_menu_for_profile')
                        );

                        continue;
                    }

                    if ($profileKey === 'admin' && $menu->is_locked_for_admin && ! $canAccess) {
                        $validator->errors()->add(
                            "permissions.{$index}.can_access",
                            __('menu_access.errors.admin_lockout_forbidden')
                        );
                    }
                }
            },
        ];
    }

    /**
     * @return array<int, bool>
     */
    public function permissionMap(): array
    {
        $map = [];
        foreach ((array) $this->validated('permissions', []) as $entry) {
            $map[(int) $entry['menu_id']] = (bool) $entry['can_access'];
        }

        return $map;
    }
}
