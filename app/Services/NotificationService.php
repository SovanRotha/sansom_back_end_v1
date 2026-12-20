<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\NotificationPreference;

class NotificationService
{
    public function __construct(private readonly TelegramBot $telegram) {}

    /** @param array<string, mixed> $data */
    public function send(
        int $userId,
        string $type,
        string $title,
        string $message,
        array $data = [],
        ?string $preference = null,
        ?string $eventKey = null,
    ): void {
        if ($preference !== null) {
            $enabled = NotificationPreference::query()
                ->where('user_id', $userId)
                ->value($preference);
            if ($enabled === false || $enabled === 0 || $enabled === '0') {
                return;
            }
        }

        if ($eventKey !== null && Notification::query()
            ->where('user_id', $userId)
            ->where('data->event_key', $eventKey)
            ->exists()) {
            return;
        }

        $notification = Notification::query()->create([
            'user_id' => $userId,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'data' => $eventKey === null ? $data : [...$data, 'event_key' => $eventKey],
        ]);
        $this->telegram->sendNotification($notification);
    }
}
