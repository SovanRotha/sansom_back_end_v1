<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FinancialAccount;
use App\Models\Goal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountBalanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Currency $usd;

    private Currency $khr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 05:00:00');
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->usd = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        $this->khr = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'KHR', 'name' => 'Riel', 'symbol' => '៛', 'decimal_places' => 0]);
    }

    public function test_expenses_lower_and_income_raises_the_balance(): void
    {
        $account = $this->account('Wallet', 100);

        $this->record($account, 'expense', 30)->assertCreated();
        $this->record($account, 'income', 12.5)->assertCreated();

        $this->assertBalance(82.5, $account);
    }

    public function test_an_expense_above_the_balance_is_refused(): void
    {
        $account = $this->account('Wallet', 100);

        $this->record($account, 'expense', 100.01)
            ->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', 'Not enough money in Wallet. It has USD 100.00, and this would leave it USD 0.01 short.');
        $this->record($account, 'expense', 100)->assertCreated();

        $this->assertBalance(0, $account);
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_an_expense_planned_for_later_is_held_back_from_spending(): void
    {
        $account = $this->account('Wallet', 100);
        $this->record($account, 'expense', 80, ['transaction_date' => '2026-12-25'])->assertCreated();

        $this->record($account, 'expense', 30)->assertUnprocessable();

        $this->assertBalance(100, $account);
    }

    public function test_a_transaction_dated_before_the_opening_day_still_changes_the_balance(): void
    {
        $account = $this->account('Wallet', 100, ['opening_balance_date' => '2026-12-20']);

        $this->record($account, 'expense', 30, ['transaction_date' => '2026-12-17'])->assertCreated();
        $this->record($account, 'expense', 70.01, ['transaction_date' => '2026-12-17'])->assertUnprocessable();

        $this->assertBalance(70, $account);
    }

    public function test_the_current_day_is_the_users_own(): void
    {
        $this->travelTo('2026-12-20 20:00:00');
        $account = $this->account('Wallet', 100);

        $this->record($account, 'income', 10, ['transaction_date' => '2026-12-21'])->assertCreated();
        $this->record($account, 'income', 25, ['transaction_date' => '2026-12-22'])->assertCreated();

        $this->assertBalance(110, $account);
    }

    public function test_a_transfer_moves_money_between_accounts(): void
    {
        $from = $this->account('Wallet', 100);
        $to = $this->account('Bank', 5);

        $this->transfer($from, $to, 40)->assertCreated()->assertJsonPath('data.transfer_account.name', 'Bank');
        $this->transfer($from, $to, 60.01)->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->assertBalance(60, $from);
        $this->assertBalance(45, $to);
    }

    public function test_a_transfer_needs_a_different_account_to_arrive_in(): void
    {
        $account = $this->account('Wallet', 100);

        $this->record($account, 'transfer', 10)->assertUnprocessable()->assertJsonValidationErrors('transfer_account_id');
        $this->transfer($account, $account, 10)->assertUnprocessable()->assertJsonValidationErrors('transfer_account_id');
    }

    public function test_a_transfer_to_another_currency_uses_the_amount_that_arrived_or_a_saved_rate(): void
    {
        $from = $this->account('Wallet', 100);
        $to = $this->account('Riel', 0, ['currency_id' => $this->khr->id]);

        $this->transfer($from, $to, 10)->assertUnprocessable()->assertJsonValidationErrors('transfer_amount');
        $this->transfer($from, $to, 10, ['transfer_amount' => 40500])->assertCreated();
        ExchangeRate::query()->create(['base_code' => 'USD', 'target_code' => 'KHR', 'rate' => 4000, 'effective_date' => '2026-12-01']);
        $this->transfer($from, $to, 10)->assertCreated();

        $this->assertBalance(80, $from);
        $this->assertBalance(80500, $to);
    }

    public function test_editing_a_transaction_moves_its_effect(): void
    {
        $wallet = $this->account('Wallet', 100);
        $bank = $this->account('Bank', 20);
        $id = $this->record($wallet, 'expense', 50)->json('data.id');

        $this->putJson("/api/transactions/{$id}", ['amount' => 100.01])->assertUnprocessable();
        $this->putJson("/api/transactions/{$id}", ['amount' => 90])->assertOk();
        $this->assertBalance(10, $wallet);
        $this->putJson("/api/transactions/{$id}", ['account_id' => $bank->id])->assertUnprocessable();
        $this->putJson("/api/transactions/{$id}", ['account_id' => $bank->id, 'amount' => 15])->assertOk();

        $this->assertBalance(100, $wallet);
        $this->assertBalance(5, $bank);
    }

    public function test_income_that_was_already_spent_cannot_be_deleted(): void
    {
        $account = $this->account('Wallet', 0);
        $incomeId = $this->record($account, 'income', 50)->json('data.id');
        $expenseId = $this->record($account, 'expense', 30)->json('data.id');

        $this->deleteJson("/api/transactions/{$incomeId}")->assertUnprocessable();
        $this->deleteJson("/api/transactions/{$expenseId}")->assertNoContent();
        $this->deleteJson("/api/transactions/{$incomeId}")->assertNoContent();

        $this->assertBalance(0, $account);
    }

    public function test_an_old_transfer_without_a_destination_can_still_be_renamed(): void
    {
        $account = $this->account('Wallet', 100);
        $transfer = Transaction::query()->create([
            'user_id' => $this->user->id, 'account_id' => $account->id, 'currency_id' => $this->usd->id,
            'amount' => 44, 'type' => 'transfer', 'transaction_date' => '2026-12-14',
        ]);

        $this->putJson("/api/transactions/{$transfer->id}", ['description' => 'Rent', 'type' => 'transfer', 'amount' => 44])->assertOk();

        $this->assertBalance(56, $account);
    }

    /** @return array<string, array{0: int, 1: string, 2: string}> */
    public static function terms(): array
    {
        return [
            'months' => [3, 'month', '2027-03-01'],
            'years' => [2, 'year', '2028-12-01'],
        ];
    }

    #[DataProvider('terms')]
    public function test_fixed_savings_take_deposits_but_let_nothing_out_until_the_term_ends(int $length, string $unit, string $maturesOn): void
    {
        $fixed = $this->fixedAccount($length, $unit);
        $wallet = $this->account('Wallet', 100);

        $this->assertSame([true, $maturesOn], [$this->fetch($fixed)['is_locked'], $this->fetch($fixed)['matures_on']]);
        $this->record($fixed, 'income', 10)->assertCreated();
        $this->transfer($wallet, $fixed, 10)->assertCreated();
        $this->record($fixed, 'expense', 1)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->transfer($fixed, $wallet, 1)->assertUnprocessable();
        $this->assertBalance(520, $fixed);

        $this->travelTo($maturesOn.' 05:00:00');
        $this->record($fixed, 'expense', 1, ['transaction_date' => $maturesOn])->assertCreated();
    }

    public function test_normal_savings_can_be_spent(): void
    {
        $this->record($this->account('Savings', 50, ['account_type' => 'savings']), 'expense', 20)->assertCreated();
    }

    public function test_fixed_savings_need_a_term_and_other_accounts_drop_it(): void
    {
        $values = ['currency_id' => $this->usd->id, 'name' => 'Fixed', 'account_type' => 'fixed_savings', 'opening_balance_date' => '2026-12-01'];
        $this->postJson('/api/financial-accounts', $values)->assertUnprocessable()->assertJsonValidationErrors(['term_length', 'term_unit']);
        $id = $this->postJson('/api/financial-accounts', [...$values, 'term_length' => 6, 'term_unit' => 'month'])
            ->assertCreated()->assertJsonPath('data.matures_on', '2027-06-01')->json('data.id');

        $this->putJson("/api/financial-accounts/{$id}", ['name' => 'Fixed 2'])->assertOk()->assertJsonPath('data.term_length', 6);
        $this->putJson("/api/financial-accounts/{$id}", ['account_type' => 'savings'])->assertOk()
            ->assertJsonPath('data.term_length', null)->assertJsonPath('data.is_locked', false);
    }

    public function test_saving_new_money_to_a_goal_raises_its_account(): void
    {
        $savings = $this->account('Savings', 100);
        $goal = $this->goal($savings);

        $id = $this->contribute($goal, 25)->assertCreated()->assertJsonPath('data.from_account_id', null)->json('data.id');
        $this->assertBalance(125, $savings);
        $this->assertSame(35.0, (float) $goal->refresh()->current_amount);

        $this->putJson("/api/goal-contributions/{$id}", ['amount' => 40])->assertOk();
        $this->assertBalance(140, $savings);
        $this->assertSame(50.0, (float) $goal->refresh()->current_amount);

        $this->deleteJson("/api/goal-contributions/{$id}")->assertNoContent();
        $this->assertBalance(100, $savings);
        $this->assertSame(10.0, (float) $goal->refresh()->current_amount);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_saving_from_another_account_moves_the_money_into_fixed_savings(): void
    {
        $fixed = $this->fixedAccount(1, 'year');
        $wallet = $this->account('Wallet', 60);
        $goal = $this->goal($fixed);

        $this->contribute($goal, 60.01, $wallet)->assertUnprocessable();
        $this->assertDatabaseCount('goal_contributions', 0);
        $id = $this->contribute($goal, 60, $wallet)->assertCreated()->assertJsonPath('data.from_account_id', $wallet->id)->json('data.id');

        $this->assertBalance(0, $wallet);
        $this->assertBalance(560, $fixed);

        $this->putJson("/api/goal-contributions/{$id}", ['from_account_id' => null])->assertOk();
        $this->assertBalance(60, $wallet);
        $this->assertBalance(560, $fixed);
    }

    public function test_money_cannot_be_saved_out_of_fixed_savings(): void
    {
        $this->contribute($this->goal($this->account('Savings', 0)), 5, $this->fixedAccount(1, 'year'))->assertUnprocessable();
    }

    public function test_a_goal_deposit_is_only_changed_through_its_contribution(): void
    {
        $this->contribute($this->goal($this->account('Savings', 0)), 5)->assertCreated();
        $transaction = Transaction::query()->sole();

        $this->putJson("/api/transactions/{$transaction->id}", ['amount' => 6])->assertUnprocessable();
        $this->deleteJson("/api/transactions/{$transaction->id}")->assertUnprocessable();
        $this->putJson("/api/transactions/{$transaction->id}", ['notes' => 'Bonus', 'amount' => 5])->assertOk();
    }

    /** @param array<string, mixed> $attributes */
    private function account(string $name, float $balance, array $attributes = []): FinancialAccount
    {
        return FinancialAccount::query()->create([
            'currency_id' => $this->usd->id,
            'name' => $name,
            'account_type' => 'bank',
            'opening_balance' => $balance,
            'opening_balance_date' => '2026-12-01',
            ...$attributes,
        ]);
    }

    private function fixedAccount(int $length, string $unit): FinancialAccount
    {
        return $this->account('Fixed', 500, ['account_type' => 'fixed_savings', 'term_length' => $length, 'term_unit' => $unit]);
    }

    private function goal(FinancialAccount $account): Goal
    {
        return Goal::query()->create([
            'user_id' => $this->user->id, 'name' => 'Trip', 'target_amount' => 1000, 'current_amount' => 10,
            'currency_id' => $this->usd->id, 'status' => 'active', 'account_id' => $account->id,
        ]);
    }

    private function contribute(Goal $goal, float $amount, ?FinancialAccount $from = null): TestResponse
    {
        return $this->postJson('/api/goal-contributions', [
            'goal_id' => $goal->id, 'amount' => $amount, 'contribution_date' => '2026-12-20', 'from_account_id' => $from?->id,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function record(FinancialAccount $account, string $type, float $amount, array $values = []): TestResponse
    {
        return $this->postJson('/api/transactions', [
            'user_id' => $this->user->id,
            'account_id' => $account->id,
            'amount' => $amount,
            'type' => $type,
            'transaction_date' => '2026-12-20T04:00:00Z',
            ...$values,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function transfer(FinancialAccount $from, FinancialAccount $to, float $amount, array $values = []): TestResponse
    {
        return $this->record($from, 'transfer', $amount, ['transfer_account_id' => $to->id, ...$values]);
    }

    /** @return array<string, mixed> */
    private function fetch(FinancialAccount $account): array
    {
        return collect($this->getJson('/api/financial-accounts')->assertOk()->json('data'))->firstWhere('id', $account->id);
    }

    private function assertBalance(float $expected, FinancialAccount $account): void
    {
        $this->assertSame($expected, (float) $this->fetch($account)['current_balance']);
    }
}
