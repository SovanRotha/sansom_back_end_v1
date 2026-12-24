<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Services\TelegramBot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function store(Request $request, TelegramBot $telegram): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'max:50'],
            'title' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string'],
            'data' => ['sometimes', 'nullable', 'array'],
        ]);
        $notification = Notification::query()->create([
            ...$validated,
            'user_id' => $request->user()->id,
        ]);
        $telegram->sendNotification($notification);

        return response()->json(['data' => $notification], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $notifications = Notification::query()->where('user_id', $request->user()->id)->latest('created_at')->latest('id')->paginate(10);

        return response()->json([
            'data' => $notifications->items(),
            'meta' => [
                'current_page' => $notifications->currentPage(),
                'last_page' => $notifications->lastPage(),
                'total' => $notifications->total(),
                'unread_count' => Notification::query()->where('user_id', $request->user()->id)->whereNull('read_at')->count(),
            ],
        ]);
    }

    public function markRead(Request $request, Notification $notification): JsonResponse
    {
        abort_unless($notification->user_id === $request->user()->id, 404);
        $notification->update(['read_at' => $notification->read_at ?? now()]);

        return response()->json(['data' => $notification->refresh()]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        Notification::query()->where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    public function destroy(Request $request, Notification $notification): JsonResponse
    {
        abort_unless($notification->user_id === $request->user()->id, 404);
        $notification->delete();

        return response()->json(status: 204);
    }

    public function preferences(Request $request): JsonResponse
    {
        $preferences = NotificationPreference::query()->firstOrCreate(['user_id' => $request->user()->id]);

        return response()->json(['data' => $this->presentPreferences($preferences)]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email_enabled' => ['sometimes', 'boolean'],
            'budget_alerts' => ['sometimes', 'boolean'],
            'savings_reminders' => ['sometimes', 'boolean'],
            'monthly_summary' => ['sometimes', 'boolean'],
            'activity_alerts' => ['sometimes', 'boolean'],
        ]);
        $preferences = NotificationPreference::query()->firstOrCreate(['user_id' => $request->user()->id]);
        $preferences->update($validated);

        return response()->json(['data' => $this->presentPreferences($preferences->refresh())]);
    }

    /** @return array<string, mixed> */
    private function presentPreferences(NotificationPreference $preferences): array
    {
        $data = $preferences->toArray();
        $data['telegram_linked'] = $preferences->hasPrivateTelegramChat();
        $data['telegram_account'] = $preferences->telegramAccountLabel();
        unset($data['telegram_link_expires_at']);

        return $data;
    }
}
