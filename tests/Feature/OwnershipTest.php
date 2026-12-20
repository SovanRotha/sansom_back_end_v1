<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\BillReminder;
use App\Models\Budget;
use App\Models\BudgetCategory;
use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\FinancialInstitution;
use App\Models\Goal;
use App\Models\GoalContribution;
use App\Models\ImportedTransaction;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\TransactionImport;
use App\Models\TransactionTag;
use App\Models\TransactionTagAssignment;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $stranger;

    private Currency $currency;

    private FinancialInstitution $bank;

    /** @var array<string, int> The owner’s record behind each address. */
    private array $records;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->stranger = User::factory()->create();
        $this->currency = Currency::query()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        $this->bank = FinancialInstitution::query()->create(['name' => 'ACLEDA', 'code' => 'ACL']);
        $this->records = $this->recordsOf($this->owner);
    }

    public function test_the_owner_sees_every_record(): void
    {
        Sanctum::actingAs($this->owner);

        foreach ($this->records as $address => $id) {
            $this->getJson("/api/{$address}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
            $this->getJson("/api/{$address}/{$id}")->assertOk();
        }
    }

    public function test_a_stranger_cannot_see_change_or_delete_any_record(): void
    {
        Sanctum::actingAs($this->stranger);

        foreach ($this->records as $address => $id) {
            $this->getJson("/api/{$address}")->assertOk()->assertJsonCount(0, 'data');
            $this->getJson("/api/{$address}/{$id}")->assertNotFound();
            $this->patchJson("/api/{$address}/{$id}", ['name' => 'Taken', 'user_id' => $this->stranger->id])->assertNotFound();
            $this->deleteJson("/api/{$address}/{$id}")->assertNotFound();
            $this->assertDatabaseHas(str_replace('-', '_', $address), ['id' => $id]);
        }
        $this->postJson("/api/user-profiles/{$this->records['user-profiles']}/avatar")->assertNotFound();
        $this->postJson("/api/transaction-imports/{$this->records['transaction-imports']}/commit")->assertNotFound();
        $this->getJson("/api/financial-institutions/{$this->bank->id}")->assertOk()->assertJsonCount(0, 'data.financial_accounts');
    }

    public function test_a_stranger_cannot_use_someone_elses_records_in_their_own(): void
    {
        Storage::fake('local');
        $mine = $this->recordsOf($this->stranger);
        Sanctum::actingAs($this->stranger);
        $account = $this->records['financial-accounts'];
        $category = $this->records['transaction-categories'];
        $transaction = $this->records['transactions'];

        $attempts = [
            ['transactions', 'account_id', $account],
            ['transactions', 'transfer_account_id', $account],
            ['transactions', 'category_id', $category],
            ['transactions', 'recurring_rule_id', $this->records['recurring-transactions']],
            ['recurring-transactions', 'account_id', $account],
            ['recurring-transactions', 'category_id', $category],
            ['bill-reminders', 'account_id', $account],
            ['bill-reminders', 'category_id', $category],
            ['goals', 'account_id', $account],
            ['goal-contributions', 'goal_id', $this->records['goals']],
            ['goal-contributions', 'from_account_id', $account],
            ['budget-categories', 'budget_id', $this->records['budgets']],
            ['budget-categories', 'category_id', $category],
            ['transaction-categories', 'parent_id', $category],
            ['transaction-tag-assignments', 'transaction_id', $transaction],
            ['transaction-tag-assignments', 'tag_id', $this->records['transaction-tags']],
            ['transaction-imports', 'account_id', $account],
            ['imported-transactions', 'import_id', $this->records['transaction-imports']],
            ['imported-transactions', 'transaction_id', $transaction],
            ['attachments', 'transaction_id', $transaction],
        ];
        foreach ($attempts as [$address, $field, $id]) {
            $this->postJson("/api/{$address}", [$field => $id])->assertJsonValidationErrors($field);
            $this->patchJson("/api/{$address}/{$mine[$address]}", [$field => $id])->assertJsonValidationErrors($field);
        }
        $this->postJson('/api/transaction-imports/analyze', [
            'account_id' => $account,
            'file' => UploadedFile::fake()->create('receipt.jpg', 20, 'image/jpeg'),
        ])->assertJsonValidationErrors('account_id');
    }

    public function test_new_records_always_belong_to_the_person_who_is_signed_in(): void
    {
        Sanctum::actingAs($this->stranger);

        $id = $this->postJson('/api/financial-accounts', [
            'user_id' => $this->owner->id,
            'currency_id' => $this->currency->id,
            'name' => 'Cash',
            'account_type' => 'cash',
            'opening_balance' => 5,
            'opening_balance_date' => '2026-01-01',
        ])->assertCreated()->json('data.id');
        $this->patchJson("/api/financial-accounts/{$id}", ['name' => 'Wallet', 'user_id' => $this->owner->id])->assertOk();
        $this->assertDatabaseHas('financial_accounts', ['id' => $id, 'name' => 'Wallet', 'user_id' => $this->stranger->id]);

        $this->postJson('/api/transaction-categories', ['user_id' => $this->owner->id, 'name' => 'Food', 'type' => 'expense', 'is_system' => true])->assertCreated();
        $this->assertDatabaseHas('transaction_categories', ['name' => 'Food', 'user_id' => $this->stranger->id, 'is_system' => false]);
        $this->postJson('/api/user-profiles', ['user_id' => $this->owner->id])->assertJsonValidationErrors('user_id');
    }

    public function test_a_system_category_can_be_used_by_everyone_but_changed_only_by_its_owner(): void
    {
        $category = TransactionCategory::query()->create(['user_id' => $this->owner->id, 'name' => 'Bills', 'type' => 'expense', 'is_system' => true]);
        Sanctum::actingAs($this->stranger);

        $this->getJson('/api/transaction-categories')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Bills');
        $this->patchJson("/api/transaction-categories/{$category->id}", ['name' => 'Taken'])->assertForbidden();
        $this->deleteJson("/api/transaction-categories/{$category->id}")->assertForbidden();
        $this->assertDatabaseHas('transaction_categories', ['id' => $category->id, 'name' => 'Bills']);
    }

    public function test_a_bank_or_currency_that_others_use_can_only_be_changed_by_an_admin(): void
    {
        Sanctum::actingAs($this->stranger);
        $this->patchJson("/api/financial-institutions/{$this->bank->id}", ['name' => 'Taken'])->assertForbidden();
        $this->deleteJson("/api/financial-institutions/{$this->bank->id}")->assertForbidden();
        $this->deleteJson("/api/financial-institutions/{$this->bank->id}/logo")->assertForbidden();
        $this->patchJson("/api/currencies/{$this->currency->id}", ['code' => 'ABC'])->assertForbidden();

        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/financial-institutions/{$this->bank->id}", ['name' => 'ACLEDA Bank'])->assertOk();

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/financial-institutions')->assertOk()->assertJsonPath('data.0.financial_accounts_count', 1);
        $this->patchJson("/api/financial-institutions/{$this->bank->id}", ['name' => 'ACLEDA'])->assertOk();
        $this->patchJson("/api/currencies/{$this->currency->id}", ['name' => 'Dollar'])->assertOk();
    }

    public function test_an_admin_counts_everyone_but_cannot_open_their_records(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $this->getJson("/api/admin/users/{$this->owner->id}")->assertOk()->assertJsonPath('data.counts.transactions', 1);
        $this->getJson('/api/admin/overview')->assertOk()->assertJsonPath('data.activity.transactions.current', 1);
        $this->getJson('/api/transactions')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/financial-accounts/{$this->records['financial-accounts']}")->assertNotFound();

        $this->deleteJson("/api/admin/users/{$this->owner->id}")->assertNoContent();
        $this->assertDatabaseMissing('financial_accounts', ['user_id' => $this->owner->id]);
        $this->assertDatabaseCount('transactions', 0);
    }

    /** @return array<string, int> */
    private function recordsOf(User $user): array
    {
        $own = ['user_id' => $user->id];
        $money = ['currency_id' => $this->currency->id];
        $account = FinancialAccount::query()->create([...$own, ...$money, 'institution_id' => $this->bank->id, 'name' => 'Savings', 'account_type' => 'bank', 'opening_balance' => 7000, 'opening_balance_date' => '2026-01-01']);
        $category = TransactionCategory::query()->create([...$own, 'name' => 'Private', 'type' => 'expense']);
        $tag = TransactionTag::query()->create([...$own, 'name' => 'Trip']);
        $rule = RecurringTransaction::query()->create([...$own, ...$money, 'account_id' => $account->id, 'amount' => 5, 'type' => 'expense', 'frequency' => 'monthly', 'start_date' => '2026-01-01', 'next_due_date' => '2026-12-31']);
        $transaction = Transaction::query()->create([...$own, ...$money, 'account_id' => $account->id, 'amount' => 5, 'type' => 'expense', 'transaction_date' => '2026-12-01']);
        $import = TransactionImport::query()->create([...$own, 'account_id' => $account->id, 'file_name' => 'a.csv', 'file_type' => 'text/csv', 'status' => 'review']);
        $budget = Budget::query()->create([...$own, ...$money, 'name' => 'Month', 'period_type' => 'monthly', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'total_amount' => 100]);
        $goal = Goal::query()->create([...$own, ...$money, 'name' => 'Laptop', 'target_amount' => 900, 'status' => 'active']);

        return [
            'financial-accounts' => $account->id,
            'transaction-categories' => $category->id,
            'transaction-tags' => $tag->id,
            'recurring-transactions' => $rule->id,
            'transactions' => $transaction->id,
            'transaction-imports' => $import->id,
            'budgets' => $budget->id,
            'goals' => $goal->id,
            'transaction-tag-assignments' => TransactionTagAssignment::query()->create(['transaction_id' => $transaction->id, 'tag_id' => $tag->id])->id,
            'imported-transactions' => ImportedTransaction::query()->create(['import_id' => $import->id, 'raw_data' => '{}', 'status' => 'pending'])->id,
            'budget-categories' => BudgetCategory::query()->create(['budget_id' => $budget->id, 'category_id' => $category->id, 'allocated_amount' => 50])->id,
            'goal-contributions' => GoalContribution::query()->create(['goal_id' => $goal->id, 'amount' => 10, 'contribution_date' => '2026-12-01'])->id,
            'attachments' => Attachment::query()->create([...$own, 'transaction_id' => $transaction->id, 'file_name' => 'a.jpg', 'file_path' => 'a.jpg', 'file_type' => 'image/jpeg', 'file_size' => 1])->id,
            'bill-reminders' => BillReminder::query()->create([...$own, ...$money, 'name' => 'Water', 'due_date' => '2026-12-31'])->id,
            'user-profiles' => UserProfile::query()->create($own)->id,
            'user-settings' => UserSetting::query()->create([...$own, 'default_currency_id' => $this->currency->id])->id,
        ];
    }
}
