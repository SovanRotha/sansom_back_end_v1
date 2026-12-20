<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_are_paged_by_ten_with_the_newest_first(): void
    {
        $user = User::factory()->create();
        $this->createNotification(User::factory()->create(), 'Private');
        foreach (range(1, 12) as $number) {
            $this->createNotification($user, "Update {$number}");
        }
        Sanctum::actingAs($user);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('data.0.title', 'Update 12')
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 2, 'total' => 12, 'unread_count' => 12]);

        $this->getJson('/api/notifications?page=2')
            ->assertOk()
            ->assertJsonPath('data.*.title', ['Update 2', 'Update 1']);
    }

    private function createNotification(User $user, string $title): void
    {
        Notification::query()->forceCreate([
            'user_id' => $user->id,
            'type' => 'transaction',
            'title' => $title,
            'message' => 'Test',
            'created_at' => '2026-12-20 00:00:00',
        ]);
    }
}
