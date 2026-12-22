<?php

namespace Tests\Feature;

use App\Models\BillReminder;
use App\Models\Currency;
use App\Models\Goal;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RecordChangeNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Currency $usd;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 02:00:00');
        config(['services.telegram.bot_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        NotificationPreference::query()->create(['user_id' => $this->user->id, 'telegram_enabled' => true, 'telegram_chat_id' => '100']);
        $this->usd = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
    }

    public function test_adding_a_record_tells_the_person_on_telegram(): void
    {
        $this->postJson('/api/goals', $this->goalValues())->assertCreated();

        $this->assertSame(['Savings goal added' => '“Laptop” was added.'], $this->messages());
        $this->assertSame(
            "🆕 <b>Savings goal added</b>\n\n<blockquote>📝 Laptop\n💰 900 \$\n📅 20 Jun 2027</blockquote>",
            $this->telegramText(),
        );
    }

    public function test_an_update_names_what_changed_and_an_unchanged_save_is_quiet(): void
    {
        $goal = Goal::query()->create(['user_id' => $this->user->id, ...$this->goalValues()]);

        $this->putJson("/api/goals/{$goal->id}", $this->goalValues())->assertOk();
        $this->putJson("/api/goals/{$goal->id}", [...$this->goalValues(), 'target_amount' => 1000, 'target_date' => '2027-07-01'])->assertOk();

        $this->assertSame(['Savings goal updated' => '“Laptop” was updated: target amount, target date.'], $this->messages());
        $this->assertStringContainsString('🔄 Changed: target amount, target date', $this->telegramText());
    }

    public function test_removing_a_record_tells_what_was_removed(): void
    {
        $bill = BillReminder::query()->create([
            'user_id' => $this->user->id, 'name' => 'Rent', 'amount' => 300, 'currency_id' => $this->usd->id, 'due_date' => '2026-12-31', 'frequency' => 'monthly',
        ]);

        $this->deleteJson("/api/bill-reminders/{$bill->id}")->assertNoContent();

        $this->assertSame(['Bill removed' => '“Rent” was removed.'], $this->messages());
        $this->assertStringContainsString("📝 Rent\n💰 300 \$\n📅 31 Dec 2026", $this->telegramText());
    }

    public function test_records_with_their_own_message_are_not_told_twice(): void
    {
        $bill = $this->postJson('/api/bill-reminders', [
            'name' => 'Rent', 'amount' => 300, 'currency_id' => $this->usd->id, 'due_date' => '2026-12-31', 'frequency' => 'monthly',
        ])->assertCreated()->json('data.id');
        $this->patchJson("/api/bill-reminders/{$bill}", ['is_paid' => true])->assertOk();

        $this->assertSame(['Bill reminder created', 'Bill marked as paid'], array_keys($this->messages()));
    }

    public function test_a_deposit_is_one_message_not_one_for_the_goal_as_well(): void
    {
        $goal = Goal::query()->create(['user_id' => $this->user->id, ...$this->goalValues()]);

        $this->postJson('/api/goal-contributions', ['goal_id' => $goal->id, 'amount' => 50, 'contribution_date' => '2026-12-20'])->assertCreated();

        $this->assertSame(['Savings deposit added' => '“To Laptop” was added.'], $this->messages());
    }

    public function test_a_saving_plan_says_how_many_steps_it_has(): void
    {
        $goal = Goal::query()->create(['user_id' => $this->user->id, ...$this->goalValues(), 'target_amount' => 70, 'target_date' => '2026-12-26']);

        $this->postJson("/api/goals/{$goal->id}/plan")->assertCreated();

        $this->assertSame(['Saving plan added' => '“Laptop” was added.'], $this->messages());
        $this->assertStringContainsString('🪜 7 steps', $this->telegramText());
    }

    public function test_a_refused_change_and_a_turned_off_setting_send_nothing(): void
    {
        $this->postJson('/api/goals', [...$this->goalValues(), 'name' => ''])->assertUnprocessable();
        $this->putJson('/api/notification-preferences', ['activity_alerts' => false])->assertOk()->assertJsonPath('data.activity_alerts', false);
        $this->postJson('/api/goals', $this->goalValues())->assertCreated();

        $this->assertSame([], $this->messages());
    }

    public function test_the_daily_analysis_is_tried_again_until_it_comes_once_that_day(): void
    {
        Sleep::fake();
        config(['services.openrouter.api_key' => 'test-key', 'services.openrouter.fallback_models' => []]);
        $insights = json_encode(['insights' => [[
            'insight_type' => 'spending', 'title' => 'Spending is steady', 'content' => 'What I noticed: little spending.', 'priority' => 'low',
            'period_start' => null, 'period_end' => null,
        ]]]);
        Http::fake([
            'https://openrouter.ai/*' => Http::sequence()
                ->push([], 503)->push([], 503)->push([], 503)
                ->push(['choices' => [['message' => ['content' => $insights]]]]),
        ]);

        $this->artisan('ai:insights:daily')->assertFailed();
        $this->assertSame(0, Notification::query()->where('type', 'ai_recommendation')->count());

        $this->travel(1)->hours();
        $this->artisan('ai:insights:daily')->assertSuccessful();
        $this->artisan('ai:insights:daily')->assertSuccessful();

        $this->assertSame(['Spending is steady'], Notification::query()->where('type', 'ai_recommendation')->pluck('title')->all());
    }

    /** @return array<string, mixed> */
    private function goalValues(): array
    {
        return ['name' => 'Laptop', 'target_amount' => 900, 'currency_id' => $this->usd->id, 'status' => 'active', 'target_date' => '2027-06-20'];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return Notification::query()->orderBy('id')->pluck('message', 'title')->all();
    }

    private function telegramText(): string
    {
        $sent = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'api.telegram.org'));
        $this->assertCount(1, $sent);

        return $sent[0][0]['text'];
    }
}
