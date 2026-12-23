<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Models\UserFeedback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FeedbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_person_sends_feedback_and_sees_only_their_own(): void
    {
        $other = User::factory()->create();
        UserFeedback::factory()->for($other)->create();
        Sanctum::actingAs($user = User::factory()->create());

        $this->postJson('/api/feedback', [
            'type' => 'suggestion',
            'subject' => 'Dark mode for charts',
            'message' => 'The charts are bright at night.',
            'status' => 'resolved',
            'user_id' => $other->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.user_id', $user->id);

        $this->getJson('/api/feedback')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject', 'Dark mode for charts');
    }

    public function test_feedback_needs_a_known_type_a_subject_and_a_message(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/feedback', ['type' => 'complaint', 'subject' => '', 'message' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type', 'subject', 'message']);

        $this->assertSame(0, UserFeedback::query()->count());
    }

    #[TestWith(['getJson', '/api/admin/feedback'])]
    #[TestWith(['patchJson', '/api/admin/feedback/1'])]
    public function test_only_admins_reach_the_feedback_inbox(string $method, string $path): void
    {
        $this->{$method}($path)->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());

        $this->{$method}($path)->assertForbidden();
    }

    public function test_admins_see_everyones_feedback_with_filters_and_counts(): void
    {
        $alex = User::factory()->create(['email' => 'alex@example.com']);
        $sam = User::factory()->create(['email' => 'sam@example.com']);
        UserFeedback::factory()->for($alex)->create(['type' => 'bug', 'subject' => 'Login fails', 'message' => 'Details']);
        UserFeedback::factory()->for($sam)->status('resolved')->create(['type' => 'suggestion', 'subject' => 'More charts']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson('/api/admin/feedback')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.counts', ['open' => 1, 'reviewing' => 0, 'resolved' => 1, 'closed' => 0]);

        $this->getJson('/api/admin/feedback?status=open')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject', 'Login fails')
            ->assertJsonPath('data.0.user.email', 'alex@example.com')
            ->assertJsonPath('data.0.message', 'Details');

        $this->getJson('/api/admin/feedback?type=suggestion')->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject', 'More charts');
        $this->getJson('/api/admin/feedback?search=sam@')->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject', 'More charts');
        $this->getJson('/api/admin/feedback?search=login')->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject', 'Login fails');
    }

    public function test_an_admin_changes_the_status_and_the_person_is_told_once(): void
    {
        $user = User::factory()->create();
        $feedback = UserFeedback::factory()->for($user)->create(['subject' => 'Login fails']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'archived'])->assertUnprocessable();

        $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'resolved'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');
        $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'resolved'])->assertOk();

        $this->assertSame('resolved', $feedback->refresh()->status);
        $notifications = Notification::query()->where('user_id', $user->id)->where('type', 'feedback')->get();
        $this->assertCount(1, $notifications);
        $this->assertStringContainsString('Login fails', $notifications->first()->message);

        $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'open'])->assertOk();
        $this->assertSame(1, Notification::query()->where('user_id', $user->id)->count());
    }

    public function test_feedback_goes_when_its_author_is_deleted(): void
    {
        $user = User::factory()->create();
        UserFeedback::factory()->for($user)->create();

        $user->delete();

        $this->assertSame(0, UserFeedback::query()->count());
    }
}
