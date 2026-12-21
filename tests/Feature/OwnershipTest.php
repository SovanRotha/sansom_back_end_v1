<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\BillReminder;
use App\Models\Budget;
use App\Models\BudgetCategory;
use App\Models\Currency;
use App\Models\ExchangeRate;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $stranger;

    /** @var array<string, int> The owner’s record behind each address. */
    private array $records;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->stranger = User::factory()->create();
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
            ['financial-accounts', 'institution_id', $this->records['financial-institutions']],
            ['financial-accounts', 'currency_id', $this->records['currencies']],
            ['recurring-transactions', 'currency_id', $this->records['currencies']],
            ['bill-reminders', 'currency_id', $this->records['currencies']],
            ['budgets', 'currency_id', $this->records['currencies']],
            ['goals', 'currency_id', $this->records['currencies']],
            ['user-settings', 'default_currency_id', $this->records['currencies']],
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
            'currency_id' => Currency::query()->create(['user_id' => $this->stranger->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2])->id,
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

    public function test_everyone_keeps_their_own_currencies_and_sees_the_rates_between_them(): void
    {
        $riel = Currency::query()->create(['user_id' => $this->owner->id, 'code' => 'KHR', 'name' => 'Riel', 'symbol' => '៛', 'decimal_places' => 0]);
        foreach (['KHR' => 4000, 'EUR' => 0.9] as $code => $rate) {
            ExchangeRate::query()->create(['base_code' => 'USD', 'target_code' => $code, 'rate' => $rate, 'effective_date' => today(), 'source' => 'FastForex']);
        }

        Sanctum::actingAs($this->stranger);
        $dollar = $this->postJson('/api/currencies', ['code' => 'USD', 'name' => 'Dollar', 'symbol' => '$', 'decimal_places' => 2])->assertCreated()->json('data.id');
        $euro = $this->postJson('/api/currencies', ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'decimal_places' => 2])->assertCreated()->json('data.id');
        $this->getJson('/api/currencies')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/exchange-rates')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.base_currency_id', $dollar)
            ->assertJsonPath('data.0.target_currency_id', $euro)
            ->assertJsonPath('data.0.target_currency.name', 'Euro');

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/exchange-rates')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.base_currency_id', $this->records['currencies'])
            ->assertJsonPath('data.0.target_currency_id', $riel->id);
    }

    public function test_everyone_keeps_their_own_list_of_banks(): void
    {
        Sanctum::actingAs($this->stranger);
        $this->postJson('/api/financial-institutions', ['name' => 'ACLEDA', 'code' => 'ACL'])->assertCreated();
        $this->postJson('/api/financial-institutions', ['name' => 'ACLEDA again', 'code' => 'ACL'])->assertJsonValidationErrors('code');
        $this->getJson('/api/financial-institutions')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.financial_accounts_count', 0);

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/financial-institutions')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->records['financial-institutions'])
            ->assertJsonPath('data.0.financial_accounts_count', 1);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/financial-institutions')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_shared_bank_becomes_a_private_copy_for_each_person_who_uses_it(): void
    {
        $migration = require database_path('migrations/2026_12_21_090000_give_banks_an_owner.php');
        $migration->down();
        DB::table('financial_institutions')->delete();
        $bank = DB::table('financial_institutions')->insertGetId(['name' => 'Wing', 'code' => 'WNG', 'logo' => 'financial-institutions/wing.png', 'is_active' => true]);
        $unused = DB::table('financial_institutions')->insertGetId(['name' => 'ABA', 'code' => 'ABA', 'is_active' => true]);
        $mine = $this->recordsOf($this->stranger, withBank: false);
        DB::table('financial_accounts')->whereIn('id', [$this->records['financial-accounts'], $mine['financial-accounts']])->update(['institution_id' => $bank]);

        $migration->up();

        $owners = fn (string $name) => DB::table('financial_institutions')->where('name', $name)->orderBy('user_id')->pluck('user_id')->all();
        $this->assertSame([$this->owner->id, $this->stranger->id], $owners('Wing'));
        $this->assertSame([$this->owner->id, $this->stranger->id], $owners('ABA'));
        $this->assertDatabaseHas('financial_institutions', ['id' => $unused, 'user_id' => $this->owner->id]);
        $this->assertDatabaseHas('financial_accounts', ['id' => $this->records['financial-accounts'], 'institution_id' => $bank]);
        $strangersCopy = DB::table('financial_institutions')->where('name', 'Wing')->where('user_id', $this->stranger->id)->value('id');
        $this->assertDatabaseHas('financial_accounts', ['id' => $mine['financial-accounts'], 'institution_id' => $strangersCopy]);
        $this->assertDatabaseHas('financial_institutions', ['id' => $strangersCopy, 'logo' => 'financial-institutions/wing.png', 'code' => 'WNG']);

        Storage::fake('public')->put('financial-institutions/wing.png', 'logo');
        Sanctum::actingAs($this->stranger);
        $this->deleteJson("/api/financial-institutions/{$strangersCopy}")->assertNoContent();
        Storage::disk('public')->assertExists('financial-institutions/wing.png');
        Sanctum::actingAs($this->owner);
        $this->deleteJson("/api/financial-institutions/{$bank}/logo")->assertOk();
        Storage::disk('public')->assertMissing('financial-institutions/wing.png');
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
        $this->assertDatabaseMissing('currencies', ['id' => $this->records['currencies']]);
        $this->assertDatabaseCount('transactions', 0);
    }

    /** @return array<string, int> */
    private function recordsOf(User $user, bool $withBank = true): array
    {
        $own = ['user_id' => $user->id];
        $currency = Currency::query()->create([...$own, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        $money = ['currency_id' => $currency->id];
        $bank = $withBank ? FinancialInstitution::query()->create([...$own, 'name' => 'ACLEDA', 'code' => 'ACL']) : null;
        $account = FinancialAccount::query()->create([...$own, ...$money, 'institution_id' => $bank?->id, 'name' => 'Savings', 'account_type' => 'bank', 'opening_balance' => 7000, 'opening_balance_date' => '2026-01-01']);
        $category = TransactionCategory::query()->create([...$own, 'name' => 'Private', 'type' => 'expense']);
        $tag = TransactionTag::query()->create([...$own, 'name' => 'Trip']);
        $rule = RecurringTransaction::query()->create([...$own, ...$money, 'account_id' => $account->id, 'amount' => 5, 'type' => 'expense', 'frequency' => 'monthly', 'start_date' => '2026-01-01', 'next_due_date' => '2026-12-31']);
        $transaction = Transaction::query()->create([...$own, ...$money, 'account_id' => $account->id, 'amount' => 5, 'type' => 'expense', 'transaction_date' => '2026-12-01']);
        $import = TransactionImport::query()->create([...$own, 'account_id' => $account->id, 'file_name' => 'a.csv', 'file_type' => 'text/csv', 'status' => 'review']);
        $budget = Budget::query()->create([...$own, ...$money, 'name' => 'Month', 'period_type' => 'monthly', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'total_amount' => 100]);
        $goal = Goal::query()->create([...$own, ...$money, 'name' => 'Laptop', 'target_amount' => 900, 'status' => 'active']);

        return [
            'currencies' => $currency->id,
            ...($bank ? ['financial-institutions' => $bank->id] : []),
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
            'user-settings' => UserSetting::query()->create([...$own, 'default_currency_id' => $currency->id])->id,
        ];
    }
}
