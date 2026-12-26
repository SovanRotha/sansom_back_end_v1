<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FinancialAccount;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TransactionImportTest extends TestCase
{
    use RefreshDatabase;

    private const OPENROUTER_URL = 'https://openrouter.ai/api/v1/chat/completions';

    private const RECEIPT_TEXT = "SAMPLE BANK\n-12.50 USD\nPayment successful\nTo: Corner Cafe\nDate: 17 Dec 2026 10:15\nRef: TEST12345";

    public function test_a_receipt_photo_is_read_after_a_temporary_ai_outage(): void
    {
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake([
            self::OPENROUTER_URL => Http::sequence()
                ->push(['error' => ['message' => 'Provider returned error']], 503)
                ->push(['error' => ['message' => 'Provider returned error']], 429)
                ->push(['choices' => [[
                    'finish_reason' => 'stop',
                    'message' => ['content' => '{"transactions":[{"amount":12.5,"type":"expense","currency_code":"USD","transaction_date":"2026-12-17","description":"Corner Cafe","reference":"TEST123"}]}'],
                ]]]),
        ]);

        $this->analyzeReceipt()
            ->assertCreated()
            ->assertJsonPath('data.transactions.0.transaction.amount', 12.5)
            ->assertJsonPath('data.transactions.0.transaction.description', 'Corner Cafe');

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request['models'] === ['vision/one', 'vision/two']);
    }

    public function test_a_lasting_ai_outage_returns_a_helpful_message_and_saves_nothing(): void
    {
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake([self::OPENROUTER_URL => Http::response(['error' => ['message' => 'Provider returned error']], 503)]);

        $this->analyzeReceipt()
            ->assertServiceUnavailable()
            ->assertExactJson(['message' => 'The AI models that read images are unavailable right now. Try again in a few minutes, or use Add transaction to enter it yourself.']);

        Http::assertSentCount(3);
        $this->assertDatabaseCount('transaction_imports', 0);
    }

    public function test_a_rejected_api_key_is_not_retried(): void
    {
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake([self::OPENROUTER_URL => Http::response(['error' => ['message' => 'No auth']], 401)]);

        $this->analyzeReceipt()
            ->assertServiceUnavailable()
            ->assertJsonPath('message', 'OpenRouter rejected the API key. Check OPENROUTER_API_KEY in the backend environment.');

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_incomplete_receipt_text_is_sent_to_the_ai_and_its_currency_is_not_overruled(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::OPENROUTER_URL => Http::response(['choices' => [[
            'finish_reason' => 'stop',
            'message' => ['content' => '{"transactions":[{"amount":12.5,"type":"expense","currency_code":"EUR","transaction_date":"2026-12-17","description":"Corner Cafe"}]}'],
        ]]])]);

        $this->analyzeReceipt("Corner Cafe\nTotal 12.50 USD")
            ->assertCreated()
            ->assertJsonPath('data.transactions.0.transaction.description', 'Corner Cafe')
            ->assertJsonPath('data.transactions.0.transaction.currency_code', 'USD');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['model'] === 'text/one'
            && str_contains($request['messages'][0]['content'], "Corner Cafe\nTotal 12.50 USD"));
    }

    public function test_a_complete_khmer_receipt_is_read_and_recorded_without_ai(): void
    {
        Http::preventStrayRequests();

        $response = $this->analyzeReceipt(
            "ប្រតិបត្តិការ KHQR ទៅ\r\nSok Dara\r\n50 $\r\nលេខយោងប្រតិបត្តិការខាងក្រៅ : ab12cd34\r\nកាលបរិច្ឆេទ : ៩ធ្ន ២០២៦ | ០៥:១៦ ល្ងាច\r\nគណនីផ្ទេរចេញ : TEST USER\r\nលេខគណនី : 012 345 6789 (ដុល្លារ)\r\nទឹកប្រាក់កាត់ចេញ : -50.00 ដុល្លារ\r\nទៅគណនី : Sok Dara\r\nលេខយោង : 10000000001",
            ['code' => '001', 'name' => 'USD'],
        )->assertCreated();

        $row = $response->json('data.transactions.0');
        $this->assertEquals([
            'amount' => 50,
            'type' => 'expense',
            'currency_code' => 'USD',
            'transaction_date' => '2026-12-09T17:16',
            'description' => 'Sok Dara',
            'reference' => '10000000001',
            'category_suggestion' => 'Other',
            'ai_note' => '',
        ], $row['transaction']);

        $this->postJson('/api/transaction-imports/'.$response->json('data.import.id').'/commit', [
            'transactions' => [['id' => $row['id'], ...$row['transaction']]],
        ])->assertOk()->assertJsonPath('data.imported_count', 1);
    }

    #[DataProvider('misreadReceiptYears')]
    public function test_a_receipt_year_that_cannot_be_right_is_corrected_and_flagged(string $text, string $date, bool $flagged): void
    {
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00'));

        $row = $this->analyzeReceipt($text)->assertCreated()->json('data.transactions.0.transaction');

        $this->assertSame($date, $row['transaction_date']);
        $this->assertSame($flagged, str_contains($row['ai_note'], 'Please check the date'));
    }

    /** @return array<string, array{string, string, bool}> */
    public static function misreadReceiptYears(): array
    {
        $receipt = fn (string $date): string => "ទៅគណនី : Sok Dara\n10,000 រៀល\nកាលបរិច្ឆេទ : {$date} | ១១:១៨ ព្រឹក\nទឹកប្រាក់កាត់ចេញ : -10,000 រៀល\nលេខយោង : 10000000001";

        return [
            'a six read as a one' => [$receipt('២៤ ធ្នូ ២០២១'), '2026-12-24T11:18', true],
            'a year in the future' => [$receipt('២០ ធ្នូ ២០២៩'), '2026-12-20T11:18', true],
            'a day still to come this year belongs to last year' => [$receipt('២៨ ធ្នូ ២០២១'), '2025-12-28T11:18', true],
            'a much older year' => [$receipt('៥ មករា ២០១៩'), '2026-01-05T11:18', true],
            'a recent receipt is kept' => [$receipt('២០ ធ្នូ ២០២៦'), '2026-12-20T11:18', false],
            'last month of last year is kept' => [$receipt('៣១ ធ្នូ ២០២៥'), '2025-12-31T11:18', false],
        ];
    }

    #[DataProvider('receiptTexts')]
    public function test_receipt_text_is_still_read_during_an_ai_outage(string $text, array $expected): void
    {
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake([self::OPENROUTER_URL => Http::response(['error' => ['message' => 'Provider returned error']], 503)]);

        $response = $this->analyzeReceipt($text)->assertCreated();

        foreach ($expected as $field => $value) {
            $response->assertJsonPath("data.transactions.0.transaction.{$field}", $value);
        }
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function receiptTexts(): array
    {
        return [
            'payment' => [self::RECEIPT_TEXT, [
                'amount' => 12.5,
                'type' => 'expense',
                'currency_code' => 'USD',
                'transaction_date' => '2026-12-17T10:15',
                'description' => 'Corner Cafe',
                'reference' => 'TEST12345',
            ]],
            'khmer riel payment' => ["7,000 រ\nកាលបរិច្ឆេទ : ១៧ ធ្នូ ២០២៦ | ០២:៣១ ល្ងាច\nទឹកប្រាក់កាត់ចេញ :-7,000 រៀល", [
                'amount' => 7000,
                'type' => 'expense',
                'currency_code' => 'KHR',
                'transaction_date' => '2026-12-17T14:31',
            ]],
            'khmer morning just after midnight' => ["7,000 រៀល\nកាលបរិច្ឆេទ : ១៧ ធ្នូ ២០២៦ | ១២:០៥ ព្រឹក", ['transaction_date' => '2026-12-17T00:05']],
            'english evening' => ["5 USD\nDec 17, 2026 | 05:16 PM", ['transaction_date' => '2026-12-17T17:16']],
            'noon' => ["5 USD\n17 Dec 2026 12:30:45 PM", ['transaction_date' => '2026-12-17T12:30']],
            'time on its own line' => ["5 USD\nDate: 2026-12-17\nTime: 08:05", ['transaction_date' => '2026-12-17T08:05']],
            'no time' => ["5 USD\n17 Dec 2026\nRef: 12:34567", ['transaction_date' => '2026-12-17']],
            'time that is unclear about morning or evening' => ["5 USD\n១៧ ធ្នូ ២០២៦ | ០៥:១៦ កខគ", ['transaction_date' => '2026-12-17']],
            'currency that is not set up in the app' => ["Paid to: Market\nAmount: 50,000 KHR", [
                'amount' => 50000,
                'type' => 'expense',
                'currency_code' => 'KHR',
                'transaction_date' => null,
            ]],
            'incoming with separators and an unclear date' => ["Account 001234567\nReceived from: Sok\nFee $0.00\n$1,250.75\n03/04/2026", [
                'amount' => 1250.75,
                'type' => 'income',
                'currency_code' => 'USD',
                'transaction_date' => null,
                'description' => 'Sok',
            ]],
        ];
    }

    public function test_the_photo_is_sent_when_its_text_has_no_transaction(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::OPENROUTER_URL => Http::sequence()
                ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"transactions":[]}']]]])
                ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"transactions":[{"amount":7,"type":"expense","currency_code":"USD"}]}']]]]),
        ]);

        $this->analyzeReceipt('~~ unreadable ~~')
            ->assertCreated()
            ->assertJsonPath('data.transactions.0.transaction.amount', 7);

        Http::assertSent(fn (Request $request): bool => ($request['models'] ?? null) === ['vision/one', 'vision/two']);
    }

    public function test_the_chosen_category_is_saved_with_the_transaction(): void
    {
        $response = $this->analyzeReceipt(self::RECEIPT_TEXT)->assertCreated();
        $category = TransactionCategory::query()->create([
            'user_id' => auth()->id(),
            'name' => 'Food',
            'type' => 'expense',
        ]);

        $this->commitFirstRow($response, ['category_id' => $category->id])->assertOk();

        $this->assertDatabaseHas('transactions', ['category_id' => $category->id, 'description' => 'Corner Cafe']);
    }

    public function test_another_users_category_is_rejected(): void
    {
        $response = $this->analyzeReceipt(self::RECEIPT_TEXT)->assertCreated();
        $user = auth()->user();
        Sanctum::actingAs(User::factory()->create());
        $category = TransactionCategory::query()->create(['name' => 'Private', 'type' => 'expense']);
        Sanctum::actingAs($user);

        $this->commitFirstRow($response, ['category_id' => $category->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('transactions.0.category_id');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_statement_times_are_kept_and_days_without_one_stay_days(): void
    {
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake([self::OPENROUTER_URL => Http::response([], 503)]);
        $csv = "Date,Time,Amount\n2026-12-01 14:20,,5\n2026-12-02,09:45,5\n2026-12-03 00:00:00,,5\n2026-12-04,,5\n";

        $this->analyzeReceipt(file: UploadedFile::fake()->createWithContent('statement.csv', $csv))
            ->assertCreated()
            ->assertJsonPath('data.transactions.*.transaction.transaction_date', [
                '2026-12-01T14:20', '2026-12-02T09:45', '2026-12-03', '2026-12-04',
            ]);
    }

    public function test_the_time_is_saved_with_the_transaction(): void
    {
        $response = $this->analyzeReceipt(self::RECEIPT_TEXT)->assertCreated();

        $this->commitFirstRow($response, ['transaction_date' => '2026-12-17T03:15:00.000Z'])->assertOk();

        $this->assertDatabaseHas('transactions', ['transaction_date' => '2026-12-17 03:15:00']);
    }

    public function test_an_import_that_costs_more_than_the_balance_is_refused(): void
    {
        $response = $this->analyzeReceipt(self::RECEIPT_TEXT)->assertCreated();

        $this->commitFirstRow($response, ['amount' => 1000.01])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('transactions');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseMissing('imported_transactions', ['status' => 'imported']);
    }

    public function test_dollars_recorded_into_a_riel_account_are_converted_at_the_saved_rate(): void
    {
        ExchangeRate::query()->create(['base_code' => 'USD', 'target_code' => 'KHR', 'rate' => 4100, 'effective_date' => '2026-01-01', 'source' => 'test']);
        $response = $this->analyzeReceipt(self::RECEIPT_TEXT, ['code' => 'KHR', 'name' => 'Cambodian Riel', 'symbol' => '៛', 'decimal_places' => 0])->assertCreated();

        $this->commitFirstRow($response, ['amount' => 0.2, 'currency_code' => 'USD'])->assertOk();

        $transaction = Transaction::query()->sole();
        $this->assertSame('820.0000', $transaction->amount);
        $this->assertStringContainsString('Converted from 0.2 USD (1 USD = 4,100 KHR)', $transaction->notes);
    }

    public function test_riel_recorded_into_a_dollar_account_uses_the_rate_the_other_way_round(): void
    {
        ExchangeRate::query()->create(['base_code' => 'USD', 'target_code' => 'KHR', 'rate' => 4000, 'effective_date' => '2026-01-01', 'source' => 'test']);
        $response = $this->analyzeReceipt(self::RECEIPT_TEXT)->assertCreated();

        $this->commitFirstRow($response, ['amount' => 10000, 'currency_code' => 'KHR'])->assertOk();

        $transaction = Transaction::query()->sole();
        $this->assertSame('2.5000', $transaction->amount);
        $this->assertStringContainsString('Converted from 10,000 KHR (1 USD = 4,000 KHR)', $transaction->notes);
    }

    public function test_without_any_exchange_rate_nothing_is_recorded_and_the_fix_is_explained(): void
    {
        config(['services.fastforex.api_key' => null]);
        $response = $this->analyzeReceipt(self::RECEIPT_TEXT, ['code' => 'KHR', 'name' => 'Cambodian Riel', 'symbol' => '៛', 'decimal_places' => 0])->assertCreated();

        $this->commitFirstRow($response, ['amount' => 1, 'currency_code' => 'USD'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.transactions.0', 'There is no exchange rate from USD to KHR yet, so it cannot be added to Saving. Rates are fetched every day, so try again later, or choose an account in USD.');

        $this->assertDatabaseCount('transactions', 0);
    }

    /** @param array<string, mixed> $changes */
    private function commitFirstRow(TestResponse $analysis, array $changes): TestResponse
    {
        $row = $analysis->json('data.transactions.0');

        return $this->postJson('/api/transaction-imports/'.$analysis->json('data.import.id').'/commit', [
            'transactions' => [['id' => $row['id'], ...$row['transaction'], ...$changes]],
        ]);
    }

    /** @param array<string, string> $currencyAttributes */
    private function analyzeReceipt(?string $receiptText = null, array $currencyAttributes = [], ?UploadedFile $file = null): TestResponse
    {
        Storage::fake('local');
        config([
            'services.openrouter.api_key' => 'test-key',
            'services.openrouter.model' => 'text/one',
            'services.openrouter.fallback_models' => [],
            'services.openrouter.vision_models' => ['vision/one', 'vision/two'],
        ]);
        Sanctum::actingAs(User::factory()->create());
        $currency = Currency::query()->create([
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
            ...$currencyAttributes,
        ]);
        $account = FinancialAccount::query()->create([
            'currency_id' => $currency->id,
            'name' => 'Saving',
            'account_type' => 'bank',
            'opening_balance' => '1000',
            'opening_balance_date' => '2026-01-01',
        ]);

        return $this->postJson('/api/transaction-imports/analyze', [
            'account_id' => $account->id,
            'file' => $file ?? UploadedFile::fake()->create('receipt.jpg', 20, 'image/jpeg'),
            'receipt_text' => $receiptText,
        ]);
    }
}
