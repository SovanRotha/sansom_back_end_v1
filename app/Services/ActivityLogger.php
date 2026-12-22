<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;

/** Writes the security log, and tells a person when they sign in on a device they never used. */
class ActivityLogger
{
    public function __construct(
        private readonly DeviceDetector $devices,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * @param  array{record_type?: string|null, record_id?: int|null, fields?: list<string>|null, status?: int|null, email?: string|null}  $details
     */
    public function log(Request $request, string $action, ?User $user, array $details = []): ActivityLog
    {
        return ActivityLog::query()->create([
            ...$this->devices->describe($request),
            'user_id' => $user?->id,
            'email' => $details['email'] ?? $user?->email,
            'action' => mb_substr($action, 0, 80),
            'record_type' => $details['record_type'] ?? null,
            'record_id' => $details['record_id'] ?? null,
            'fields' => $details['fields'] ?? null,
            'status' => $details['status'] ?? null,
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);
    }

    /** A successful sign-in, with a warning to the person when the device is new to them. */
    public function signedIn(Request $request, User $user): void
    {
        $entry = $this->log($request, 'login', $user, ['status' => 200]);

        $earlier = ActivityLog::query()
            ->where('user_id', $user->id)
            ->whereIn('action', ['login', 'register'])
            ->whereKeyNot($entry->id);
        // Someone with no history yet, such as everyone just after this log began, is not warned.
        if (! (clone $earlier)->exists()) {
            return;
        }
        $known = $earlier
            ->where('device_type', $entry->device_type)
            ->where(fn ($query) => $entry->os === null ? $query->whereNull('os') : $query->where('os', $entry->os))
            ->where(fn ($query) => $entry->browser === null ? $query->whereNull('browser') : $query->where('browser', $entry->browser))
            ->exists();
        if ($known) {
            return;
        }

        $device = $this->deviceText($entry);
        $this->notifications->send(
            (int) $user->id,
            'security',
            'New sign-in to your account',
            'Your Sansom account was just signed in on '.$device.($entry->ip_address ? ' (IP '.$entry->ip_address.')' : '')
                .'. If this was not you, change your password now.',
            ['activity_log_id' => $entry->id, 'device' => $device, 'ip_address' => $entry->ip_address],
        );
    }

    /** Such as "iPhone 15 Pro · iOS 18.2 · Sansom app". */
    public function deviceText(ActivityLog $entry): string
    {
        $name = $entry->device_name ?? match ($entry->device_type) {
            'computer' => 'a computer',
            'phone' => 'a phone',
            'tablet' => 'a tablet',
            default => 'another device',
        };

        return implode(' · ', array_filter([$name, $entry->os, $entry->browser]));
    }
}
