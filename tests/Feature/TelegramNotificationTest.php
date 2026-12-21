<?php

namespace Tests\Feature;

use App\Models\BillReminder;
use App\Models\Budget;
use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\Goal;
use App\Models\NotificationPreference;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Currency $currency;

    private FinancialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.bot_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->user = User::factory()->create();
        NotificationPreference::query()->create([
            'user_id' => $this->user->id,
            'telegram_enabled' => true,
            'telegram_chat_id' => '100',
        ]);
        $this->currency = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'KHR', 'name' => 'Riel', 'symbol' => '៛', 'decimal_places' => 0]);
        $this->account = FinancialAccount::query()->create([
            'user_id' => $this->user->id,
            'currency_id' => $this->currency->id,
            'name' => 'Daily <cash>',
            'account_type' => 'bank',
            'opening_balance' => '100000',
            'opening_balance_date' => '2026-01-01',
        ]);
    }

    #[DataProvider('transactionTypes')]
    public function test_a_recorded_transaction_leads_with_its_direction_and_amount(string $type, string $headline, string $title): void
    {
        Sanctum::actingAs($this->user);
        $isTransfer = $type === 'transfer';
        $destination = $this->account->replicate()->fill(['name' => 'Bank']);
        $destination->save();

        $this->postJson('/api/transactions', [
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
            'amount' => 7000,
            'transaction_date' => '2026-12-17T08:15:30Z',
            'description' => 'Noodles & tea',
            'type' => $type,
            'transfer_account_id' => $isTransfer ? $destination->id : null,
        ])->assertCreated();

        $accounts = 'Daily &lt;cash&gt;'.($isTransfer ? ' → Bank' : '');
        $this->assertSame(
            "{$headline}\n\n<blockquote>👤 Noodles &amp; tea\n🏦 {$accounts}</blockquote>",
            $this->sentMessage(),
        );
        $this->assertDatabaseHas('notifications', ['title' => $title]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function transactionTypes(): array
    {
        return [
            'expense' => ['expense', '🔴 <b>Money out  −7,000 ៛</b>', 'Expense recorded'],
            'income' => ['income', '🟢 <b>Money in  +7,000 ៛</b>', 'Income recorded'],
            'transfer' => ['transfer', '🔵 <b>Transfer  7,000 ៛</b>', 'Transfer recorded'],
        ];
    }

    public function test_a_transaction_entered_for_another_day_shows_that_day(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/transactions', [
            'user_id' => $this->user->id,
            'account_id' => $this->account->id,
            'amount' => 7000,
            'transaction_date' => '2026-12-17',
            'type' => 'expense',
        ])->assertCreated();

        $this->assertStringContainsString('📅 17 Dec 2026', $this->sentMessage());
    }

    public function test_a_single_import_shows_the_transaction_and_its_date(): void
    {
        $transaction = $this->createTransaction('expense', '7000', 'Noodle shop');

        $this->notify('transaction_import', 'Bank transactions imported', ['transaction_ids' => [$transaction->id]]);

        $this->assertSame(
            "🔴 <b>Money out  −7,000 ៛</b>\n\n<blockquote>👤 Noodle shop\n🏦 Daily &lt;cash&gt;\n📅 17 Dec 2026</blockquote>\n\n📥 Imported from bank file",
            $this->sentMessage(),
        );
    }

    public function test_an_import_with_a_time_shows_it_in_the_users_time_zone(): void
    {
        $transaction = $this->createTransaction('expense', '7000', 'Noodle shop');
        $transaction->update(['transaction_date' => '2026-12-16 19:30:00']);

        $this->notify('transaction_import', 'Bank transactions imported', ['transaction_ids' => [$transaction->id]]);

        $this->assertStringContainsString('📅 17 Dec 2026, 02:30', $this->sentMessage());
    }

    public function test_a_large_import_lists_ten_transactions_and_totals_all_of_them(): void
    {
        $ids = [$this->createTransaction('income', '2000.50', 'Refund')->id];
        for ($number = 1; $number <= 11; $number++) {
            $ids[] = $this->createTransaction('expense', '1000', "Shop {$number}")->id;
        }

        $this->notify('transaction_import', 'Bank transactions imported', ['transaction_ids' => $ids]);

        $message = $this->sentMessage();
        $this->assertStringStartsWith("📥 <b>12 transactions imported</b>\n🏦 Daily &lt;cash&gt;", $message);
        $this->assertStringContainsString("🟢 <b>+2,000.50 ៛</b>  Refund\n🔴 <b>−1,000 ៛</b>  Shop 1\n", $message);
        $this->assertStringContainsString('…and 2 more', $message);
        $this->assertStringNotContainsString('Shop 10', $message);
        $this->assertStringEndsWith("🟢 Money in: <b>2,000.50 ៛</b>\n🔴 Money out: <b>11,000 ៛</b>", $message);
    }

    #[DataProvider('billStates')]
    public function test_bill_messages_have_an_icon_for_their_state(string $type, string $title, string $icon): void
    {
        $bill = BillReminder::query()->create([
            'user_id' => $this->user->id,
            'name' => 'Internet',
            'amount' => '60000',
            'currency_id' => $this->currency->id,
            'due_date' => '2026-12-28',
        ]);

        $this->notify($type, $title, ['bill_reminder_id' => $bill->id]);

        $this->assertSame("{$icon} <b>{$title}  60,000 ៛</b>\n\n<blockquote>🧾 Internet\n📅 Due 28 Dec 2026</blockquote>", $this->sentMessage());
    }

    /** @return array<string, array{string, string, string}> */
    public static function billStates(): array
    {
        return [
            'new' => ['bill_reminder', 'Bill reminder created', '🧾'],
            'due soon' => ['bill_reminder', 'Bill due soon', '⏰'],
            'overdue' => ['bill_reminder', 'Bill overdue', '🚨'],
            'paid' => ['payment', 'Bill marked as paid', '✅'],
        ];
    }

    public function test_goal_and_budget_messages_show_progress(): void
    {
        $goal = Goal::query()->create([
            'user_id' => $this->user->id,
            'name' => 'Laptop',
            'target_amount' => '1000',
            'currency_id' => $this->currency->id,
            'status' => 'active',
        ]);
        $budget = Budget::query()->create([
            'user_id' => $this->user->id,
            'name' => 'December',
            'period_type' => 'monthly',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'total_amount' => '500',
            'currency_id' => $this->currency->id,
        ]);
        $category = TransactionCategory::query()->create(['user_id' => $this->user->id, 'name' => 'Food', 'type' => 'expense']);
        $budgetCategory = $budget->categories()->create(['category_id' => $category->id, 'allocated_amount' => '200', 'spent_amount' => '250']);

        $this->notify('savings_goal', 'Savings goal updated', ['goal_id' => $goal->id, 'saved_amount' => 600.0]);
        $this->notify('budget_alert', 'Budget limit reached', ['budget_category_id' => $budgetCategory->id]);

        $this->assertSame("🌱 <b>Savings goal updated</b>\n\n<blockquote>🎯 Laptop\n💰 600 ៛ of 1,000 ៛</blockquote>\n\n▰▰▰▰▰▰▱▱▱▱ <b>60%</b>", $this->sentMessage(0));
        $this->assertSame("🚨 <b>Budget limit reached</b>\n\n<blockquote>🏷 Food\n📊 December\n💸 250 ៛ of 200 ៛</blockquote>\n\n▰▰▰▰▰▰▰▰▰▰ <b>125%</b>", $this->sentMessage(1));
    }

    public function test_recommendations_are_split_into_short_marked_lines(): void
    {
        $this->notify('ai_recommendation', 'Your new AI finance recommendations', [], "• Food is rising\nWhat I noticed: You spent < 50. Recommended next step: Set a limit.");

        $this->assertSame(
            "🤖 <b>Your new AI finance recommendations</b>\n\n<blockquote>💡 <b>Food is rising</b>\n👀 You spent &lt; 50.\n👉 Set a limit.</blockquote>",
            $this->sentMessage(),
        );
    }

    public function test_another_users_transaction_is_never_shown(): void
    {
        $transaction = $this->createTransaction('expense', '7000', 'Private purchase', User::factory()->create());

        $this->notify('transaction', 'Hello', ['transaction_id' => $transaction->id], 'Plain text');

        $this->assertSame("💳 <b>Hello</b>\n\n<blockquote>Plain text</blockquote>", $this->sentMessage());
    }

    private function createTransaction(string $type, string $amount, string $description, ?User $user = null): Transaction
    {
        return Transaction::query()->create([
            'user_id' => ($user ?? $this->user)->id,
            'account_id' => $this->account->id,
            'amount' => $amount,
            'currency_id' => $this->currency->id,
            'transaction_date' => '2026-12-17',
            'description' => $description,
            'type' => $type,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function notify(string $type, string $title, array $data, string $message = 'Message'): void
    {
        app(NotificationService::class)->send($this->user->id, $type, $title, $message, $data);
    }

    private function sentMessage(int $index = 0): string
    {
        /** @var Request $request */
        $request = Http::recorded()[$index][0];
        $this->assertSame('HTML', $request['parse_mode']);

        return $request['text'];
    }
}
