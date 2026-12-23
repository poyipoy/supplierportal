<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\FileInspection;
use App\Models\User;
use App\Services\FileSecurity\FileInspectionService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class ProfileAvatarService
{
    public const TARGET_SIZE = 256;

    public const MAX_SOURCE_DIMENSION = 4096;

    public const MAX_SOURCE_PIXELS = 12_000_000;

    private const PROFILE = 'profile_avatar';

    /** @var list<string> */
    private const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png'];

    public function __construct(
        private readonly FileInspectionService $fileInspection,
    ) {}

    public function replace(User $user, UploadedFile $file): User
    {
        $inspected = $this->fileInspection->inspectUpload($file, self::PROFILE, 'avatar');
        if (! in_array($inspected->mimeType, self::ALLOWED_MIME_TYPES, true)) {
            throw ValidationException::withMessages(['avatar' => __('file_security.errors.type')]);
        }

        $isPng = $inspected->mimeType === 'image/png';
        $outputExt = $isPng ? 'png' : 'jpg';
        $tempPath = $this->reencodeSquareAvatar($file->getPathname(), $isPng);

        try {
            $desiredPrivatePath = 'avatars/'.$user->id.'/'.Str::uuid().'.'.$outputExt;
            $stored = $this->fileInspection->storePath(
                $tempPath,
                'avatar.'.$outputExt,
                self::PROFILE,
                $desiredPrivatePath,
                'avatar',
            );
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }

        $previousPath = null;
        $previousInspectionId = null;

        try {
            $updatedUser = DB::transaction(function () use ($user, $stored, &$previousPath, &$previousInspectionId): User {
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $previousPath = $locked->avatar_path;
                $previousInspectionId = $locked->avatar_file_inspection_id;

                $locked->forceFill([
                    'avatar_path' => $stored['file_path'],
                    'avatar_file_inspection_id' => $stored['file_inspection_id'],
                    'avatar_updated_at' => now(),
                ])->save();

                return $locked;
            });
        } catch (\Throwable $exception) {
            $this->deleteStoredAsset($stored['file_path'], $stored['file_inspection_id']);
            throw $exception;
        }

        if ($previousPath !== null || $previousInspectionId !== null) {
            $this->deleteStoredAsset($previousPath, $previousInspectionId);
        }

        $user->forceFill($updatedUser->only(['avatar_path', 'avatar_file_inspection_id', 'avatar_updated_at']));

        return $updatedUser;
    }

    public function remove(User $user): void
    {
        $previousPath = null;
        $previousInspectionId = null;

        DB::transaction(function () use ($user, &$previousPath, &$previousInspectionId): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($locked->avatar_path === null && $locked->avatar_file_inspection_id === null) {
                return;
            }

            $previousPath = $locked->avatar_path;
            $previousInspectionId = $locked->avatar_file_inspection_id;

            $locked->forceFill([
                'avatar_path' => null,
                'avatar_file_inspection_id' => null,
                'avatar_updated_at' => null,
            ])->save();
        });

        if ($previousPath !== null || $previousInspectionId !== null) {
            $this->deleteStoredAsset($previousPath, $previousInspectionId);
        }

        $user->forceFill([
            'avatar_path' => null,
            'avatar_file_inspection_id' => null,
            'avatar_updated_at' => null,
        ]);
    }

    public function canViewPeerAvatar(User $viewer, User $target): bool
    {
        if (! $viewer->isAuthenticationEligible()) {
            return false;
        }

        if ((int) $viewer->id === (int) $target->id) {
            return true;
        }

        if ($viewer->isSupplier()) {
            return Conversation::query()
                ->forUser($viewer)
                ->where(function ($query) use ($target): void {
                    $query->where('conversations.purchasing_user_id', $target->id)
                        ->orWhereHas('messages', function ($messages) use ($target): void {
                            $messages->where('sender_id', $target->id)
                                ->where('visibility', 'external')
                                ->where('type', '!=', 'system');
                        });
                })
                ->exists();
        }

        return Conversation::query()
            ->forUser($viewer)
            ->where(function ($query) use ($target): void {
                $query->where('conversations.supplier_user_id', $target->id)
                    ->orWhere('conversations.purchasing_user_id', $target->id)
                    ->orWhereHas('participants', fn ($participants) => $participants->where('user_id', $target->id))
                    ->orWhereHas('messages', fn ($messages) => $messages->where('sender_id', $target->id));
            })
            ->exists();
    }

    public function streamResponse(Request $request, User $target): Response
    {
        abort_unless(
            $target->hasAvatar()
            && ! str_contains($target->avatar_path, '..')
            && ! str_starts_with($target->avatar_path, '/'),
            404,
        );

        $disk = Storage::disk('private');
        $fullPath = $disk->path($target->avatar_path);
        abort_unless(is_file($fullPath), 404);

        $inspection = FileInspection::find($target->avatar_file_inspection_id);
        abort_unless(
            $inspection !== null
            && $inspection->status === FileInspection::STATUS_VALIDATED
            && $inspection->file_path === $target->avatar_path
            && in_array($inspection->file_type, self::ALLOWED_MIME_TYPES, true)
            && filesize($fullPath) === $inspection->file_size
            && hash_equals($inspection->sha256, (string) hash_file('sha256', $fullPath)),
            404,
        );

        $etag = '"'.$inspection->sha256.'"';
        $headers = [
            'ETag' => $etag,
            'Cache-Control' => 'private, no-cache',
            'Vary' => 'Cookie',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];

        if ($this->etagMatches($request->headers->get('If-None-Match'), $etag)) {
            return response('', 304, $headers);
        }

        $ext = $inspection->file_type === 'image/png' ? 'png' : 'jpg';

        return $disk->response(
            $target->avatar_path,
            'avatar.'.$ext,
            ['Content-Type' => $inspection->file_type, ...$headers],
            HeaderUtils::DISPOSITION_INLINE,
        );
    }

    private function reencodeSquareAvatar(string $sourcePath, bool $isPng): string
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagecopyresampled')) {
            throw ValidationException::withMessages(['avatar' => __('file_security.errors.read')]);
        }

        $info = @getimagesize($sourcePath);
        $rawWidth = (int) ($info[0] ?? 0);
        $rawHeight = (int) ($info[1] ?? 0);
        $expectedType = $isPng ? IMAGETYPE_PNG : IMAGETYPE_JPEG;
        if (
            $rawWidth < 1
            || $rawHeight < 1
            || ($info[2] ?? null) !== $expectedType
            || $rawWidth > self::MAX_SOURCE_DIMENSION
            || $rawHeight > self::MAX_SOURCE_DIMENSION
            || $rawWidth > intdiv(self::MAX_SOURCE_PIXELS, $rawHeight)
        ) {
            throw ValidationException::withMessages(['avatar' => __('file_security.errors.image')]);
        }

        $source = $isPng ? @imagecreatefrompng($sourcePath) : @imagecreatefromjpeg($sourcePath);
        if (! $source) {
            throw ValidationException::withMessages(['avatar' => __('file_security.errors.image')]);
        }

        if (! $isPng && function_exists('exif_read_data') && function_exists('imagerotate')) {
            $exif = @exif_read_data($sourcePath);
            $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
            $angle = match ($orientation) {
                3 => 180,
                6 => -90,
                8 => 90,
                default => 0,
            };
            if ($angle !== 0) {
                $rotated = @imagerotate($source, $angle, 0);
                if ($rotated) {
                    $source = $rotated;
                }
            }
        }

        $srcWidth = imagesx($source);
        $srcHeight = imagesy($source);
        if ($srcWidth < 1 || $srcHeight < 1) {
            throw ValidationException::withMessages(['avatar' => __('file_security.errors.image')]);
        }

        $side = min($srcWidth, $srcHeight);
        $srcX = intdiv($srcWidth - $side, 2);
        $srcY = intdiv($srcHeight - $side, 2);

        $dest = imagecreatetruecolor(self::TARGET_SIZE, self::TARGET_SIZE);
        if (! $dest) {
            throw ValidationException::withMessages(['avatar' => __('file_security.errors.read')]);
        }

        if ($isPng) {
            imagealphablending($dest, false);
            imagesavealpha($dest, true);
            $transparent = imagecolorallocatealpha($dest, 0, 0, 0, 127);
            imagefilledrectangle($dest, 0, 0, self::TARGET_SIZE, self::TARGET_SIZE, $transparent);
        }

        if (! imagecopyresampled($dest, $source, 0, 0, $srcX, $srcY, self::TARGET_SIZE, self::TARGET_SIZE, $side, $side)) {
            throw ValidationException::withMessages(['avatar' => __('file_security.errors.image')]);
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'adasi_avatar_');
        if (! is_string($tempPath) || $tempPath === '') {
            throw ValidationException::withMessages(['avatar' => __('file_security.errors.write')]);
        }

        $written = $isPng
            ? @imagepng($dest, $tempPath, 6)
            : @imagejpeg($dest, $tempPath, 86);

        unset($source, $dest);

        if (! $written || ! is_file($tempPath) || filesize($tempPath) <= 0) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            throw ValidationException::withMessages(['avatar' => __('file_security.errors.write')]);
        }

        return $tempPath;
    }

    private function deleteStoredAsset(?string $path, ?int $inspectionId): void
    {
        if (is_string($path) && $path !== '') {
            try {
                Storage::disk('private')->delete($path);
            } catch (\Throwable $cleanupFailure) {
                report($cleanupFailure);
            }
        }

        if ($inspectionId !== null) {
            try {
                FileInspection::query()->whereKey($inspectionId)->delete();
            } catch (\Throwable $cleanupFailure) {
                report($cleanupFailure);
            }
        }
    }

    private function etagMatches(?string $headerValue, string $expectedEtag): bool
    {
        if (! is_string($headerValue) || trim($headerValue) === '') {
            return false;
        }

        foreach (explode(',', $headerValue) as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed === '*') {
                return true;
            }
            if (str_starts_with($trimmed, 'W/')) {
                $trimmed = trim(substr($trimmed, 2));
            }
            if (hash_equals($expectedEtag, $trimmed)) {
                return true;
            }
        }

        return false;
    }
}
