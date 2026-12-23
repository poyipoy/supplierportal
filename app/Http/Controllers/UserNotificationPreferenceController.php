<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateNotificationPreferenceRequest;
use App\Models\Conversation;
use App\Models\NotificationMute;
use App\Services\NotificationPreferenceService;
use App\Services\UserPreferenceService;
use App\Support\PortalContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class UserNotificationPreferenceController extends Controller
{
    public function index(Request $request, NotificationPreferenceService $notifications): View
    {
        $user = $request->user();
        $events = $notifications->eventsFor($user);
        $categoryOrder = array_flip(config('notification_categories.order', []));
        uasort($events, fn (array $left, array $right): int => ($categoryOrder[$left['category']] ?? PHP_INT_MAX) <=> ($categoryOrder[$right['category']] ?? PHP_INT_MAX));

        $deliveryPreferences = [];
        foreach (array_keys($events) as $key) {
            $deliveryPreferences[$key] = $notifications->deliveryFor($user, $key) === 'silent' ? 'silent' : 'normal';
        }

        $canManageMutedConversations = $user->isPurchasing()
            || ($user->isSupplier() && $notifications->hasSupplierScope($user, PortalContext::SCOPE_IMPORT));

        $mutedConversations = new Collection;
        if ($canManageMutedConversations) {
            $mutedIds = $notifications->mutedSubjectIds($user, NotificationMute::TYPE_CONVERSATION);
            if ($mutedIds !== []) {
                $mutedConversations = Conversation::query()
                    ->forUser($user->id)
                    ->whereIn('id', $mutedIds)
                    ->with([
                        'conversable',
                        'purchasingUser:id,name',
                        'supplierUser:id,name',
                        'supplierUser.supplier:id,user_id,company_name',
                    ])
                    ->latest('updated_at')
                    ->get();
            }
        }

        return view('profile.notifications', [
            'events' => $events,
            'effectivePreferences' => $notifications->effectivePreferences($user),
            'deliveryPreferences' => $deliveryPreferences,
            'canManageMutedConversations' => $canManageMutedConversations,
            'mutedConversations' => $mutedConversations,
        ]);
    }

    /** "Don't show again" from a popup: keep the notification in the center, stop its popup. */
    public function silence(
        Request $request,
        NotificationPreferenceService $notifications,
        UserPreferenceService $preferences,
    ): JsonResponse {
        $validated = $request->validate([
            'event' => ['required', 'string', 'max:100'],
        ]);
        $user = $request->user();
        $key = $notifications->keyForSourceEvent($user, $validated['event']);
        if ($key === null) {
            return response()->json([
                'success' => false,
                'message' => __('common.notification.silence_failed'),
            ], 422);
        }

        if ($notifications->deliveryFor($user, $key) === 'normal') {
            $preferences->saveNotificationPreferences($user, [$key => true], [$key => 'silent']);
        }

        return response()->json([
            'success' => true,
            'message' => __('notifications.feedback.silenced'),
        ]);
    }

    public function reset(Request $request, UserPreferenceService $preferences): RedirectResponse
    {
        $preferences->resetNotificationPreferences($request->user());

        return redirect()->route('profile.notifications')->with('success', __('notifications.feedback.reset'));
    }

    public function update(
        UpdateNotificationPreferenceRequest $request,
        NotificationPreferenceService $notifications,
        UserPreferenceService $preferences,
    ): RedirectResponse {
        $user = $request->user();
        $normalized = $notifications->normalize($user, $request->validated('notification_preferences'));
        $delivery = (array) $request->validated('notification_delivery', []);
        $preferences->saveNotificationPreferences($user, $normalized, $delivery);

        return redirect()->route('profile.notifications')->with('success', __('notifications.feedback.saved'));
    }
}
