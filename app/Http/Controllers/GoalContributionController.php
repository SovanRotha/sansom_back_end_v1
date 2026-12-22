<?php

namespace App\Http\Controllers;

use App\Models\FinancialAccount;
use App\Models\Goal;
use App\Models\GoalContribution;
use App\Models\GoalPlanStep;
use App\Models\Transaction;
use App\Rules\Own;
use App\Services\AccountBalanceService;
use App\Services\GoalReminders;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class GoalContributionController extends Controller
{
    public function __construct(private AccountBalanceService $balances) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => GoalContribution::query()->with(['goal', 'transaction'])->get()
                ->each(fn (GoalContribution $contribution): GoalContribution => $this->withSource($contribution)),
        ]);
    }

    public function store(Request $request, GoalReminders $reminders): JsonResponse
    {
        $validated = $request->validate([
            'goal_id' => ['required', 'integer', new Own(Goal::class)],
            'amount' => ['required', 'numeric', 'gt:0'],
            'contribution_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
            'from_account_id' => ['nullable', 'integer', new Own(FinancialAccount::class)],
            'plan_step_id' => ['nullable', 'integer'],
        ]);
        $sourceId = $validated['from_account_id'] ?? null;
        $goal = Goal::query()->findOrFail($validated['goal_id']);
        $step = $this->planStep($goal, $validated['plan_step_id'] ?? null);
        $savedBefore = (float) $goal->current_amount;
        unset($validated['plan_step_id']);

        $contribution = $this->balances->guard(
            [$goal->account_id, $sourceId],
            $request->user(),
            function (Collection $accounts) use ($validated, $goal, $sourceId, $step): GoalContribution {
                $contribution = GoalContribution::query()->create($validated);
                $this->moveMoney($contribution, $goal, $goal->account_id, $sourceId, $accounts);
                $goal->increment('current_amount', $validated['amount']);
                $step?->update(['goal_contribution_id' => $contribution->id]);

                return $contribution;
            },
        );

        $reminders->afterSaving($goal->refresh(), $savedBefore);

        return response()->json(['data' => $this->withSource($contribution->refresh())], 201);
    }

    public function show(GoalContribution $goalContribution): JsonResponse
    {
        return response()->json(['data' => $this->withSource($goalContribution)]);
    }

    public function update(Request $request, GoalContribution $goalContribution, GoalReminders $reminders): JsonResponse
    {
        $validated = $request->validate([
            'goal_id' => ['sometimes', 'required', 'integer', new Own(Goal::class)],
            'amount' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'contribution_date' => ['sometimes', 'required', 'date'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'from_account_id' => ['sometimes', 'nullable', 'integer', new Own(FinancialAccount::class)],
        ]);

        $currentSourceId = $this->sourceId($goalContribution);
        $sourceId = array_key_exists('from_account_id', $validated) ? $validated['from_account_id'] : $currentSourceId;
        $oldGoal = $goalContribution->goal;
        $oldAmount = $goalContribution->amount;
        $goalContribution->fill($validated);
        $goal = Goal::query()->findOrFail($goalContribution->goal_id);
        $movesMoney = $goalContribution->isDirty(['goal_id', 'amount', 'contribution_date']) || (int) $sourceId !== (int) $currentSourceId;
        $savedBefore = (float) $goal->current_amount - ($goal->is($oldGoal) ? (float) $oldAmount : 0);
        $keptIn = $goal->is($oldGoal) ? $this->destinationId($goalContribution) ?? $goal->account_id : $goal->account_id;

        $this->balances->guard(
            [$goalContribution->transaction?->account_id, $goalContribution->transaction?->transfer_account_id, $keptIn, $sourceId],
            $request->user(),
            function (Collection $accounts) use ($goalContribution, $movesMoney, $oldGoal, $oldAmount, $goal, $keptIn, $sourceId): void {
                if ($goalContribution->isDirty('goal_id')) {
                    // A step of the old goal's plan is no longer saved by this contribution.
                    GoalPlanStep::query()->where('goal_contribution_id', $goalContribution->id)->update(['goal_contribution_id' => null]);
                }
                $goalContribution->save();
                if ($movesMoney) {
                    $oldGoal->decrement('current_amount', $oldAmount);
                    $goal->increment('current_amount', $goalContribution->amount);
                    $this->moveMoney($goalContribution, $goal, $keptIn, $sourceId, $accounts);
                }
            },
        );

        if ($movesMoney) {
            $reminders->afterSaving($goal->refresh(), $savedBefore);
        }

        return response()->json(['data' => $this->withSource($goalContribution->refresh())]);
    }

    public function destroy(Request $request, GoalContribution $goalContribution): JsonResponse
    {
        $transaction = $goalContribution->transaction;
        $this->balances->guard(
            [$transaction?->account_id, $transaction?->transfer_account_id],
            $request->user(),
            function () use ($goalContribution, $transaction): void {
                $goalContribution->goal->decrement('current_amount', $goalContribution->amount);
                $goalContribution->delete();
                $transaction?->delete();
            },
        );

        return response()->json(status: 204);
    }

    /**
     * Put the saved money in the account that keeps the goal: as a transfer when it comes from
     * another account, or as money in when it is new.
     *
     * @param  Collection<int, FinancialAccount>  $accounts
     */
    private function moveMoney(GoalContribution $contribution, Goal $goal, ?int $keptIn, ?int $sourceId, Collection $accounts): void
    {
        $destination = $accounts->get($keptIn);
        if ($sourceId !== null && ($destination === null || $destination->id === $sourceId)) {
            throw ValidationException::withMessages([
                'from_account_id' => [$destination === null
                    ? "Edit “{$goal->name}” first and choose the account that keeps its money."
                    : "{$destination->name} already keeps this goal’s money. Choose another account, or leave this empty for new money."],
            ]);
        }
        if ($destination === null) {
            $contribution->transaction?->delete();

            return;
        }

        $source = $accounts->get($sourceId);
        $date = $contribution->contribution_date;
        $amount = (float) $contribution->amount;
        $received = $this->balances->convert($amount, $destination, $goal->currency_id, $date, 'amount');
        $values = [
            'user_id' => $goal->user_id,
            'account_id' => $source?->id ?? $destination->id,
            'amount' => $source === null ? $received : $this->balances->convert($amount, $source, $goal->currency_id, $date, 'from_account_id'),
            'currency_id' => $source?->currency_id ?? $destination->currency_id,
            'transaction_date' => $date->toDateString(),
            'description' => 'Saved to '.$goal->name,
            'type' => $source === null ? 'income' : 'transfer',
            'transfer_account_id' => $source === null ? null : $destination->id,
            'transfer_amount' => $source === null || $source->currency_id === $destination->currency_id ? null : $received,
        ];

        if ($contribution->transaction === null) {
            $contribution->update(['transaction_id' => Transaction::query()->create($values)->id]);
        } else {
            $contribution->transaction->update($values);
        }
    }

    /** The open step of the goal's saving plan that this contribution saves, if it names one. */
    private function planStep(Goal $goal, ?int $stepId): ?GoalPlanStep
    {
        if ($stepId === null) {
            return null;
        }
        $step = $goal->planSteps()->whereKey($stepId)->first();
        if ($step === null || $step->goal_contribution_id !== null) {
            throw ValidationException::withMessages([
                'plan_step_id' => [$step === null ? 'This step is not part of the goal’s plan.' : 'This step is already saved.'],
            ]);
        }

        return $step;
    }

    private function sourceId(GoalContribution $contribution): ?int
    {
        $transaction = $contribution->transaction;

        return $transaction?->type === 'transfer' ? $transaction->account_id : null;
    }

    private function destinationId(GoalContribution $contribution): ?int
    {
        $transaction = $contribution->transaction;

        return $transaction?->type === 'transfer' ? $transaction->transfer_account_id : $transaction?->account_id;
    }

    private function withSource(GoalContribution $contribution): GoalContribution
    {
        $contribution->loadMissing(['goal', 'transaction']);

        return $contribution->forceFill(['from_account_id' => $this->sourceId($contribution)]);
    }
}
