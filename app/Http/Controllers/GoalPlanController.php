<?php

namespace App\Http\Controllers;

use App\Models\Goal;
use App\Services\SavingPlan;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GoalPlanController extends Controller
{
    public function show(Request $request, Goal $goal): JsonResponse
    {
        return response()->json(['data' => $this->plan($goal, $this->today($request))]);
    }

    /**
     * Makes a new plan for what is left to save. Steps already saved stay as they are, and the
     * target amount and date can be set at the same time.
     */
    public function store(Request $request, Goal $goal, SavingPlan $plans): JsonResponse
    {
        $today = $this->today($request);
        $validated = $request->validate([
            'frequency' => ['nullable', Rule::in(['recommended', ...SavingPlan::FREQUENCIES])],
            'target_amount' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'target_date' => ['sometimes', 'required', 'date', 'after_or_equal:'.$today->toDateString()],
        ]);

        $goal->fill(collect($validated)->only(['target_amount', 'target_date'])->all());
        if ($goal->target_date === null) {
            throw ValidationException::withMessages(['target_date' => ['Choose the date you want to reach this goal by.']]);
        }
        $until = CarbonImmutable::parse($goal->target_date->toDateString());
        if ($until->lessThan($today)) {
            throw ValidationException::withMessages(['target_date' => ['This goal’s date has passed. Choose a new date to plan for.']]);
        }

        $remaining = (float) $goal->target_amount - (float) $goal->current_amount;
        if ($remaining <= 0) {
            throw ValidationException::withMessages(['target_amount' => ['You have already saved enough for this goal.']]);
        }

        $chosen = $validated['frequency'] ?? 'recommended';
        $frequency = $chosen === 'recommended' ? SavingPlan::recommendedFrequency($today, $until) : $chosen;
        $steps = $plans->make($remaining, $today, $until, $frequency, (int) ($goal->currency?->decimal_places ?? 2));

        DB::transaction(function () use ($goal, $chosen, $steps): void {
            $goal->plan_frequency = $chosen;
            $goal->save();
            $goal->planSteps()->whereNull('goal_contribution_id')->delete();
            $goal->planSteps()->createMany($steps);
        });

        return response()->json(['data' => $this->plan($goal->refresh(), $today)], 201);
    }

    /** Takes away the steps that are not saved yet. */
    public function destroy(Goal $goal): JsonResponse
    {
        DB::transaction(function () use ($goal): void {
            $goal->planSteps()->whereNull('goal_contribution_id')->delete();
            $goal->update(['plan_frequency' => null]);
        });

        return response()->json(status: 204);
    }

    /**
     * @return array{goal: Goal, frequency: string|null, recommended_frequency: string|null, steps: mixed}
     */
    private function plan(Goal $goal, CarbonImmutable $today): array
    {
        $goal->load(['currency', 'account', 'contributions' => fn ($query) => $query->orderBy('contribution_date')->orderBy('id')]);
        $until = $goal->target_date === null ? null : CarbonImmutable::parse($goal->target_date->toDateString());

        return [
            'goal' => $goal,
            'frequency' => $goal->plan_frequency,
            'recommended_frequency' => $until === null || $until->lessThan($today) ? null : SavingPlan::recommendedFrequency($today, $until),
            'steps' => $goal->planSteps()->get(),
        ];
    }

    /** Today where the person lives, so a plan made in the morning in Phnom Penh starts that day. */
    private function today(Request $request): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($request->user()->timezone())->toDateString());
    }
}
