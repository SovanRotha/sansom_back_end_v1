<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function store(Request $request, NotificationService $notifications): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['present', 'nullable', 'integer', 'exists:users,id'],
            'title' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        // Every connected Telegram chat is one request, so many people take longer.
        set_time_limit(0);
        $sent = 0;
        User::query()
            ->whereNull('blocked_at')
            ->when($validated['user_id'], fn ($query, int $userId) => $query->whereKey($userId))
            ->select('id')
            ->chunkById(200, function ($users) use ($notifications, $validated, &$sent): void {
                foreach ($users as $user) {
                    $notifications->send($user->id, 'announcement', trim($validated['title']), trim($validated['message']));
                    $sent++;
                }
            });

        return response()->json(['data' => ['sent' => $sent]], 201);
    }
}
