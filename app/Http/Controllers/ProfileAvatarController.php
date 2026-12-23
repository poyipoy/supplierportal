<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileAvatarUpdateRequest;
use App\Models\User;
use App\Services\ProfileAvatarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Symfony\Component\HttpFoundation\Response;

class ProfileAvatarController extends Controller
{
    public function __construct(
        private readonly ProfileAvatarService $avatars,
    ) {}

    public function showSelf(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user !== null && $user->isAuthenticationEligible(), 403);

        return $this->avatars->streamResponse($request, $user);
    }

    public function showPeer(Request $request, User $user): Response
    {
        $viewer = $request->user();
        abort_unless($viewer !== null && $this->avatars->canViewPeerAvatar($viewer, $user), 403);

        return $this->avatars->streamResponse($request, $user);
    }

    public function store(ProfileAvatarUpdateRequest $request): JsonResponse|RedirectResponse
    {
        $updated = $this->avatars->replace($request->user(), $request->file('avatar'));
        $request->session()->flash('status', 'avatar-updated');

        if ($request->expectsJson()) {
            return response()->json([
                'redirect' => route('profile.edit', [], false),
                'avatar_url' => $updated->avatarUrlForSelf(),
            ]);
        }

        return Redirect::route('profile.edit');
    }

    public function destroy(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->isAuthenticationEligible(), 403);

        $this->avatars->remove($user);
        $request->session()->flash('status', 'avatar-removed');

        if ($request->expectsJson()) {
            return response()->json([
                'redirect' => route('profile.edit', [], false),
                'avatar_url' => null,
            ]);
        }

        return Redirect::route('profile.edit');
    }
}
