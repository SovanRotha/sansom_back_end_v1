<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Goal;
use App\Models\User;
use App\Services\SavingPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

class SavingPlanTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Currency $usd;

    protected function setUp(): void
    {
        parent::setUp();

        // 9:00 in Phnom Penh, the default timezone.
        $this->travelTo('2026-12-20 02:00:00');
        $this->app->instance(SavingPlan::class, new SavingPlan(new Randomizer(new Mt19937(7))));
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->usd = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
    }

    public function test_a_short_goal_is_split_into_varied_daily_amounts_that_reach_the_target(): void
    {
        $goal = $this->goal(target: 150, saved: 0, date: '2027-01-18');

        $steps = $this->steps($this->makePlan($goal)->assertCreated()->assertJsonPath('data.frequency', 'recommended'));

        $this->assertCount(30, $steps);
        $this->assertSame('2026-12-20', $steps->first()['due_date']);
        $this->assertSame('2027-01-18', $steps->last()['due_date']);
        $this->assertEqualsWithDelta(150, $steps->sum('amount'), 0.001);
        $this->assertGreaterThan(3, $steps->pluck('amount')->unique()->count());
        $this->assertTrue($steps->every(fn (array $step): bool => fmod((float) $step['amount'], 1.0) === 0.0));
    }

    /** @return array<string, array{string, int}> */
    public static function lengths(): array
    {
        return [
            'two months' => ['2027-02-17', 60],
            'six months' => ['2027-06-19', 26],
            'two years' => ['2028-12-19', 24],
        ];
    }

    #[DataProvider('lengths')]
    public function test_how_often_to_save_follows_how_long_there_is(string $date, int $count): void
    {
        $goal = $this->goal(target: 6000, saved: 0, date: $date);

        $steps = $this->steps($this->makePlan($goal)->assertCreated());

        $this->assertCount($count, $steps);
        $this->assertEqualsWithDelta(6000, $steps->sum('amount'), 0.001);
    }

    public function test_a_chosen_frequency_is_kept_and_only_what_is_left_is_planned(): void
    {
        $goal = $this->goal(target: 500, saved: 120, date: '2027-03-20');

        $steps = $this->steps($this->makePlan($goal, ['frequency' => 'monthly'])->assertCreated()->assertJsonPath('data.frequency', 'monthly'));

        $this->assertSame(['2026-12-20', '2027-01-20', '2027-02-20', '2027-03-20'], $steps->pluck('due_date')->all());
        $this->assertEqualsWithDelta(380, $steps->sum('amount'), 0.001);
    }

    public function test_riel_amounts_are_whole_and_small_goals_get_fewer_steps(): void
    {
        $riel = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'KHR', 'name' => 'Riel', 'symbol' => '៛', 'decimal_places' => 0]);
        $goal = $this->goal(target: 40_000, saved: 0, date: '2027-01-18', currency: $riel);
        $small = $this->goal(target: 10, saved: 0, date: '2027-01-18');

        $rielSteps = $this->steps($this->makePlan($goal)->assertCreated());
        $smallSteps = $this->steps($this->makePlan($small)->assertCreated());

        $this->assertSame(40_000.0, $rielSteps->sum(fn (array $step): float => (float) $step['amount']));
        $this->assertTrue($rielSteps->every(fn (array $step): bool => fmod((float) $step['amount'], 100.0) === 0.0));
        $this->assertCount(10, $smallSteps);
        $this->assertSame('2027-01-18', $smallSteps->last()['due_date']);
        $this->assertEqualsWithDelta(10, $smallSteps->sum('amount'), 0.001);
    }

    public function test_the_target_can_be_set_while_planning(): void
    {
        $goal = $this->goal(target: 100, saved: 0, date: null);

        $this->makePlan($goal, ['target_amount' => 70, 'target_date' => '2026-12-26'])->assertCreated();

        $this->assertSame('2026-12-26', $goal->refresh()->target_date->toDateString());
        $this->assertEqualsWithDelta(70, (float) $goal->target_amount, 0.001);
        $this->assertSame(7, $goal->planSteps()->count());
    }

    public function test_a_plan_needs_a_date_ahead_and_something_left_to_save(): void
    {
        $this->makePlan($this->goal(target: 100, saved: 0, date: null))
            ->assertUnprocessable()->assertJsonValidationErrors('target_date');
        $this->makePlan($this->goal(target: 100, saved: 0, date: '2026-12-19'))
            ->assertUnprocessable()->assertJsonValidationErrors('target_date');
        $this->makePlan($this->goal(target: 100, saved: 0, date: '2027-01-01'), ['target_date' => '2026-12-19'])
            ->assertUnprocessable()->assertJsonValidationErrors('target_date');
        $this->makePlan($this->goal(target: 100, saved: 100, date: '2027-01-01'))
            ->assertUnprocessable()->assertJsonValidationErrors('target_amount');
        $this->makePlan($this->goal(target: 100, saved: 0, date: '2027-01-01'), ['frequency' => 'hourly'])
            ->assertUnprocessable()->assertJsonValidationErrors('frequency');
    }

    public function test_today_is_the_persons_own_day(): void
    {
        // Already 21 December in Phnom Penh, still 20 December in UTC.
        $this->travelTo('2026-12-20 18:00:00');
        $goal = $this->goal(target: 30, saved: 0, date: '2026-12-23');

        $steps = $this->steps($this->makePlan($goal)->assertCreated());

        $this->assertSame(['2026-12-21', '2026-12-22', '2026-12-23'], $steps->pluck('due_date')->all());
    }

    public function test_saving_a_step_ticks_it_off_until_the_contribution_is_deleted(): void
    {
        $goal = $this->goal(target: 150, saved: 0, date: '2027-01-18');
        $step = $this->steps($this->makePlan($goal))->first();

        $contribution = $this->saveStep($goal, $step)->assertCreated()->json('data.id');
        $this->saveStep($goal, $step)->assertUnprocessable()->assertJsonPath('errors.plan_step_id.0', 'This step is already saved.');

        $this->getJson("/api/goals/{$goal->id}/plan")->assertOk()
            ->assertJsonPath('data.steps.0.goal_contribution_id', $contribution)
            ->assertJsonPath('data.goal.current_amount', number_format((float) $step['amount'], 4, '.', ''));

        $this->deleteJson("/api/goal-contributions/{$contribution}")->assertNoContent();
        $this->getJson("/api/goals/{$goal->id}/plan")->assertJsonPath('data.steps.0.goal_contribution_id', null);
    }

    public function test_a_step_of_another_goal_cannot_be_saved(): void
    {
        $goal = $this->goal(target: 150, saved: 0, date: '2027-01-18');
        $other = $this->goal(target: 150, saved: 0, date: '2027-01-18');
        $step = $this->steps($this->makePlan($other))->first();

        $this->saveStep($goal, $step)->assertUnprocessable()->assertJsonPath('errors.plan_step_id.0', 'This step is not part of the goal’s plan.');
    }

    public function test_a_new_plan_keeps_saved_steps_and_plans_the_rest(): void
    {
        $goal = $this->goal(target: 150, saved: 0, date: '2027-01-18');
        $steps = $this->steps($this->makePlan($goal));
        $this->saveStep($goal, $steps[0])->assertCreated();
        $this->saveStep($goal, $steps[1])->assertCreated();
        $savedIds = [$steps[0]['id'], $steps[1]['id']];

        $plan = $this->steps($this->makePlan($goal, ['frequency' => 'weekly'])->assertCreated());

        $this->assertSame($savedIds, $plan->whereNotNull('goal_contribution_id')->pluck('id')->values()->all());
        $this->assertEqualsWithDelta(150, $plan->sum('amount'), 0.001);
        $this->assertCount(7, $plan);

        $this->deleteJson("/api/goals/{$goal->id}/plan")->assertNoContent();
        $this->assertSame($savedIds, $goal->planSteps()->pluck('id')->all());
    }

    public function test_someone_elses_goal_has_no_plan_to_see_or_make(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $goal = $this->goal(target: 100, saved: 0, date: '2027-01-01');
        Sanctum::actingAs($this->user);

        $this->getJson("/api/goals/{$goal->id}/plan")->assertNotFound();
        $this->makePlan($goal)->assertNotFound();
        $this->deleteJson("/api/goals/{$goal->id}/plan")->assertNotFound();
        $this->assertDatabaseCount('goal_plan_steps', 0);
    }

    private function goal(float $target, float $saved, ?string $date, ?Currency $currency = null): Goal
    {
        return Goal::query()->create([
            'user_id' => $this->user->id, 'name' => 'Trip', 'target_amount' => $target, 'current_amount' => $saved,
            'currency_id' => ($currency ?? $this->usd)->id, 'status' => 'active', 'target_date' => $date,
        ]);
    }

    /** @param  array<string, mixed>  $values */
    private function makePlan(Goal $goal, array $values = []): TestResponse
    {
        return $this->postJson("/api/goals/{$goal->id}/plan", $values);
    }

    /** @param  array<string, mixed>  $step */
    private function saveStep(Goal $goal, array $step): TestResponse
    {
        return $this->postJson('/api/goal-contributions', [
            'goal_id' => $goal->id, 'amount' => $step['amount'], 'contribution_date' => '2026-12-20', 'plan_step_id' => $step['id'],
        ]);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function steps(TestResponse $response): Collection
    {
        return collect($response->json('data.steps'));
    }
}
