<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Goal;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GoalReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Currency $usd;

    protected function setUp(): void
    {
        parent::setUp();

        // 9:00 on 20 December in Phnom Penh.
        $this->travelTo('2026-12-20 02:00:00');
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->usd = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
    }

    public function test_each_milestone_is_told_once_as_money_is_saved(): void
    {
        $goal = $this->goal();

        $this->contribute($goal, 30)->assertCreated();
        $this->contribute($goal, 10)->assertCreated();
        $this->contribute($goal, 15)->assertCreated();
        $this->contribute($goal, 60)->assertCreated();

        $this->assertSame(['25% of your goal saved', '50% of your goal saved', 'Savings goal reached'], $this->titles());
        $this->assertSame(
            'You have saved 30 $ of 100 $ for “Laptop”. 70 $ to go.',
            Notification::query()->where('title', '25% of your goal saved')->value('message'),
        );
    }

    public function test_undoing_and_saving_again_does_not_repeat_a_milestone(): void
    {
        $goal = $this->goal();

        $first = $this->contribute($goal, 30)->json('data.id');
        $this->deleteJson("/api/goal-contributions/{$first}")->assertNoContent();
        $this->contribute($goal, 30)->assertCreated();

        $this->assertSame(['25% of your goal saved'], $this->titles());
    }

    public function test_milestones_follow_the_savings_reminders_setting_but_reaching_the_goal_is_always_told(): void
    {
        NotificationPreference::query()->create(['user_id' => $this->user->id, 'savings_reminders' => false]);
        $goal = $this->goal();

        $this->contribute($goal, 80)->assertCreated();
        $this->contribute($goal, 20)->assertCreated();

        $this->assertSame(['Savings goal reached'], $this->titles());
    }

    public function test_a_daily_goal_reminds_on_each_day_nothing_was_saved_with_the_plans_step(): void
    {
        $goal = $this->goal(mode: 'daily', date: '2026-12-29');
        $goal->planSteps()->createMany([
            ['due_date' => '2026-12-19', 'amount' => 4],
            ['due_date' => '2026-12-20', 'amount' => 6],
            ['due_date' => '2026-12-21', 'amount' => 5],
        ]);

        $this->artisan('notifications:generate')->assertSuccessful();
        $this->artisan('notifications:generate')->assertSuccessful();

        $reminder = Notification::query()->where('type', 'savings_reminder')->sole();
        $this->assertSame('Time to save for “Laptop”', $reminder->title);
        $this->assertSame('You have not saved for “Laptop” today. 100 $ to go with 9 days left.', $reminder->message);
        $this->assertSame('Today’s step: 6 $ · 4 $ from earlier steps', $reminder->data['tip']);

        $this->travelTo('2026-12-21 02:00:00');
        $this->contribute($goal, 5, '2026-12-21')->assertCreated();
        $this->artisan('notifications:generate')->assertSuccessful();

        $this->assertSame(1, Notification::query()->where('type', 'savings_reminder')->count());
    }

    public function test_a_daily_goal_without_a_plan_suggests_an_even_share(): void
    {
        $this->goal(mode: 'daily', date: '2026-12-29');

        $this->artisan('notifications:generate')->assertSuccessful();

        $this->assertSame('About 10 $ a day reaches it', Notification::query()->where('type', 'savings_reminder')->sole()->data['tip']);
    }

    /** @return array<string, array{string, string|null}> */
    public static function daysBefore(): array
    {
        return [
            'thirty days' => ['2027-01-19', '30 days left for “Laptop”'],
            'a week' => ['2026-12-27', '7 days left for “Laptop”'],
            'one day' => ['2026-12-21', '1 day left for “Laptop”'],
            'the day itself' => ['2026-12-20', 'Today is the day for “Laptop”'],
            'the day after' => ['2026-12-19', 'The date for “Laptop” has passed'],
            'eight days' => ['2026-12-28', null],
            'two days after' => ['2026-12-18', null],
        ];
    }

    #[DataProvider('daysBefore')]
    public function test_a_normal_goal_reminds_only_as_its_date_gets_close(string $date, ?string $title): void
    {
        $this->goal(date: $date);

        $this->artisan('notifications:generate')->assertSuccessful();

        $this->assertSame($title === null ? [] : [$title], $this->titles());
    }

    public function test_a_reached_or_paused_goal_does_not_remind(): void
    {
        $this->goal(mode: 'daily', date: '2026-12-27', saved: 100);
        $this->goal(mode: 'daily', date: '2026-12-27', status: 'paused');

        $this->artisan('notifications:generate')->assertSuccessful();

        $this->assertSame([], $this->titles());
    }

    public function test_the_reminder_reaches_telegram_with_what_to_save(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        NotificationPreference::query()->create(['user_id' => $this->user->id, 'telegram_enabled' => true, 'telegram_chat_id' => '100']);
        $this->goal(mode: 'daily', date: '2026-12-29');

        $this->artisan('notifications:generate')->assertSuccessful();

        /** @var Request $request */
        $request = Http::recorded()[0][0];
        $this->assertStringContainsString('💡 About 10 $ a day reaches it', $request['text']);
    }

    public function test_the_reminder_choice_is_saved_and_checked(): void
    {
        $goal = $this->goal();

        $this->patchJson("/api/goals/{$goal->id}", ['reminder_mode' => 'daily'])->assertOk()->assertJsonPath('data.reminder_mode', 'daily');
        $this->patchJson("/api/goals/{$goal->id}", ['reminder_mode' => 'hourly'])->assertUnprocessable()->assertJsonValidationErrors('reminder_mode');
        $this->postJson('/api/goals', [
            'name' => 'Bike', 'target_amount' => 50, 'currency_id' => $this->usd->id, 'status' => 'active',
        ])->assertCreated()->assertJsonPath('data.reminder_mode', 'milestones');
    }

    private function goal(string $mode = 'milestones', ?string $date = null, float $saved = 0, string $status = 'active'): Goal
    {
        return Goal::query()->create([
            'user_id' => $this->user->id, 'name' => 'Laptop', 'target_amount' => 100, 'current_amount' => $saved,
            'currency_id' => $this->usd->id, 'status' => $status, 'target_date' => $date, 'reminder_mode' => $mode,
        ]);
    }

    private function contribute(Goal $goal, float $amount, string $date = '2026-12-20'): TestResponse
    {
        return $this->postJson('/api/goal-contributions', ['goal_id' => $goal->id, 'amount' => $amount, 'contribution_date' => $date]);
    }

    /** @return list<string> Milestones and reminders, leaving out the messages for each record change. */
    private function titles(): array
    {
        return Notification::query()->where('type', '!=', 'record_change')->orderBy('id')->pluck('title')->all();
    }
}
