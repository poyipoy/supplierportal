<?php

namespace App\Http\Requests;

use App\Services\ProfileAvatarService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class ProfileAvatarUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAuthenticationEligible() ?? false;
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        return [
            'avatar' => [
                'bail',
                'required',
                'file',
                'mimes:jpg,jpeg,png',
                'max:2048',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile || ! $value->isValid()) {
                        $fail(__('validation.uploaded', ['attribute' => $this->avatarAttributeLabel()]));

                        return;
                    }

                    $path = $this->resolveReadablePath($value);
                    if ($path === '') {
                        $fail(__('validation.uploaded', ['attribute' => $this->avatarAttributeLabel()]));

                        return;
                    }

                    $dimensions = @getimagesize($path);
                    $width = (int) ($dimensions[0] ?? 0);
                    $height = (int) ($dimensions[1] ?? 0);

                    if (
                        $width < 1
                        || $height < 1
                        || $width > ProfileAvatarService::MAX_SOURCE_DIMENSION
                        || $height > ProfileAvatarService::MAX_SOURCE_DIMENSION
                    ) {
                        $fail(__('validation.dimensions', ['attribute' => $this->avatarAttributeLabel()]));
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'avatar' => $this->avatarAttributeLabel(),
        ];
    }

    private function avatarAttributeLabel(): string
    {
        return __('profile.avatar_title');
    }

    private function resolveReadablePath(UploadedFile $file): string
    {
        $pathname = $file->getPathname();
        if ($pathname !== '' && is_file($pathname) && is_readable($pathname)) {
            return $pathname;
        }

        $realPath = $file->getRealPath();
        if (is_string($realPath) && $realPath !== '' && is_file($realPath) && is_readable($realPath)) {
            return $realPath;
        }

        return '';
    }
}
