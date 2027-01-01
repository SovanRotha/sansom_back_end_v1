<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FinancialAccount;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\RentalBill;
use App\Models\RentalRoom;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TelegramNotificationFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RentalTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Currency $usd;

    private Currency $khr;

    private FinancialAccount $aba;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-28');
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->usd = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        $this->khr = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'KHR', 'name' => 'Riel', 'symbol' => '៛', 'decimal_places' => 0]);
        ExchangeRate::query()->create(['base_code' => 'USD', 'target_code' => 'KHR', 'rate' => 4000, 'effective_date' => '2026-12-01']);
        $this->aba = FinancialAccount::query()->create([
            'currency_id' => $this->usd->id, 'name' => 'ABA', 'account_type' => 'bank', 'opening_balance' => 0, 'opening_balance_date' => '2026-12-01',
        ]);
    }

    public function test_a_bill_adds_rent_the_meters_used_and_fees_in_their_own_currencies(): void
    {
        $room = $this->room();

        $response = $this->bill($room, ['electricity_start' => 1180, 'water_start' => 305, 'electricity_reading' => 1250, 'water_reading' => 313])
            ->assertCreated();

        $this->assertSame([
            ['Rent', 120, $this->usd->id],
            ['Electricity', 70000, $this->khr->id],
            ['Water', 20000, $this->khr->id],
            ['Trash', 2000, $this->khr->id],
            ['Wi-Fi', 5, $this->usd->id],
        ], collect($response->json('data.lines'))->map(fn (array $line) => [$line['label'], $line['amount'], $line['currency_id']])->all());
        $response->assertJsonPath('data.lines.1.usage', 70)
            ->assertJsonPath('data.total_amount', '148.0000')
            ->assertJsonPath('data.status', 'unpaid')
            ->assertJsonPath('data.due_date', '2027-01-05T00:00:00.000000Z')
            ->assertJsonPath('data.tenant.name', 'Dara');
    }

    public function test_the_next_bill_starts_from_the_last_reading(): void
    {
        $room = $this->room();
        $this->bill($room, ['electricity_start' => 1180, 'electricity_reading' => 1250])->assertCreated();

        $this->bill($room, ['electricity_reading' => 1300], '2027-02')
            ->assertCreated()
            ->assertJsonPath('data.lines.1.previous', 1250)
            ->assertJsonPath('data.lines.1.usage', 50);
        $this->getJson('/api/rental-properties')->assertJsonPath('data.0.rooms.0.last_readings.electricity.reading', 1300);
    }

    public function test_the_preview_works_the_bill_out_without_saving_it(): void
    {
        $room = $this->room();

        $this->postJson('/api/rental-bills/preview', ['room_id' => $room->id, 'period' => '2027-01', 'electricity_start' => 100, 'electricity_reading' => 110])
            ->assertOk()
            ->assertJsonPath('data.lines.1.amount', 10000);
        $this->assertSame(0, RentalBill::query()->count());
    }

    public function test_riel_is_rounded_to_100(): void
    {
        $room = $this->room(['electricity_rate' => 1050]);

        $this->bill($room, ['electricity_start' => 0, 'electricity_reading' => 33])
            ->assertJsonPath('data.lines.1.amount', 34700);
    }

    public function test_readings_that_cannot_be_used_are_refused(): void
    {
        $room = $this->room();

        $this->bill($room, ['electricity_reading' => 1250])->assertJsonValidationErrors(['electricity_start' => 'starting number']);
        $this->bill($room, ['electricity_start' => 1300, 'electricity_reading' => 1250])->assertJsonValidationErrors(['electricity_reading' => 'lower than the last one (1,300)']);
        $this->bill($room, ['electricity_start' => 1180, 'electricity_reading' => 1250])->assertCreated();
        $this->bill($room, ['electricity_reading' => 1260])->assertJsonValidationErrors(['period' => 'already has a bill for January 2027']);
    }

    public function test_new_readings_work_the_bill_out_again_until_it_is_paid(): void
    {
        $room = $this->room();
        $bill = $this->bill($room, ['electricity_start' => 1180, 'electricity_reading' => 1250])->json('data');

        $this->putJson("/api/rental-bills/{$bill['id']}", ['electricity_reading' => 1240])
            ->assertOk()
            ->assertJsonPath('data.lines.1.previous', 1180)
            ->assertJsonPath('data.lines.1.usage', 60);

        $this->pay($bill['id'], 10)->assertCreated();
        $this->putJson("/api/rental-bills/{$bill['id']}", ['electricity_reading' => 1245])->assertJsonValidationErrors('electricity_reading');
        $this->putJson("/api/rental-bills/{$bill['id']}", ['notes' => 'Paid late'])->assertOk()->assertJsonPath('data.notes', 'Paid late');
    }

    public function test_payments_can_be_partial_and_become_income_in_the_chosen_account(): void
    {
        $billId = $this->bill($this->room())->json('data.id');
        $cash = FinancialAccount::query()->create([
            'currency_id' => $this->khr->id, 'name' => 'Cash riel', 'account_type' => 'cash', 'opening_balance' => 0, 'opening_balance_date' => '2026-12-01',
        ]);

        $this->pay($billId, 100)->assertCreated();
        $this->getJson("/api/rental-bills/{$billId}")->assertJsonPath('data.status', 'partial')->assertJsonPath('data.balance_due', 25.5);
        $this->pay($billId, 30)->assertJsonValidationErrors(['amount' => 'Only 25.5 USD is still owed']);
        $this->pay($billId, 25.5, $cash)->assertCreated();

        $this->getJson("/api/rental-bills/{$billId}")->assertJsonPath('data.status', 'paid');
        $this->assertSame(
            [['ABA', 'income', '100.0000'], ['Cash riel', 'income', '102000.0000']],
            Transaction::query()->with('account')->orderBy('id')->get()->map(fn (Transaction $transaction) => [$transaction->account->name, $transaction->type, $transaction->amount])->all(),
        );
        $this->assertSame('Rent · Riverside · Room 3 · January 2027', Transaction::query()->first()->description);
    }

    public function test_bills_still_owed_from_earlier_months_can_be_listed(): void
    {
        $room = $this->room();
        $november = $this->bill($room, period: '2026-11')->json('data');
        $this->pay($november['id'], (float) $november['total_amount'])->assertCreated();
        $decemberId = $this->bill($room, period: '2026-12')->json('data.id');
        $this->pay($decemberId, 60)->assertCreated();
        $this->bill($room)->assertCreated();

        $this->getJson('/api/rental-bills?unpaid=1&before=2027-01')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $decemberId)
            ->assertJsonPath('data.0.balance_due', 65.5);
    }

    public function test_meter_day_makes_the_bills_of_many_rooms_at_once(): void
    {
        $room = $this->room();
        $other = $this->otherRoom($room);

        $response = $this->postJson('/api/rental-bills/batch', [
            'property_id' => $room->property_id,
            'period' => '2027-01',
            'rooms' => [
                ['room_id' => $room->id, 'electricity_start' => 1180, 'electricity_reading' => 1250],
                ['room_id' => $other->id, 'electricity_start' => 500, 'electricity_reading' => 510],
            ],
        ])->assertCreated();

        $this->assertSame(['143.0000', '108.0000'], array_column($response->json('data'), 'total_amount'));
        $this->getJson('/api/rental-properties')
            ->assertJsonPath('data.0.rooms.0.last_readings.electricity.reading', 1250)
            ->assertJsonPath('data.0.rooms.1.last_readings.electricity.reading', 510);
    }

    public function test_meter_day_saves_nothing_when_a_row_is_wrong_and_names_the_row(): void
    {
        $room = $this->room();
        $other = $this->otherRoom($room);
        $this->bill($room)->assertCreated();

        $this->postJson('/api/rental-bills/batch', [
            'property_id' => $room->property_id,
            'period' => '2027-02',
            'rooms' => [
                ['room_id' => $other->id, 'electricity_start' => 500, 'electricity_reading' => 510],
                ['room_id' => $room->id, 'electricity_start' => 900, 'electricity_reading' => 800],
            ],
        ])->assertJsonValidationErrors(['rooms.1.electricity_reading' => 'lower than the last one']);
        $this->postJson('/api/rental-bills/batch', [
            'property_id' => $room->property_id,
            'period' => '2027-01',
            'rooms' => [['room_id' => $other->id], ['room_id' => $room->id]],
        ])->assertJsonValidationErrors(['rooms.1.room_id' => 'already has a bill for January 2027']);

        $this->assertSame(1, RentalBill::query()->count());
    }

    public function test_the_owners_payment_qr_is_kept_for_the_bill_sent_to_tenants(): void
    {
        $room = $this->room();
        $qr = 'data:image/png;base64,'.base64_encode('a tiny picture');

        $this->putJson("/api/rental-properties/{$room->property_id}", ['payment_qr' => $qr, 'payment_note' => 'ABA 000 111 222'])
            ->assertOk()
            ->assertJsonPath('data.payment_qr', $qr)
            ->assertJsonPath('data.payment_note', 'ABA 000 111 222');
        $this->bill($room)->assertJsonPath('data.room.property.payment_note', 'ABA 000 111 222')->assertJsonMissingPath('data.room.property.payment_qr');
        $this->putJson("/api/rental-properties/{$room->property_id}", ['payment_qr' => 'https://example.com/qr.png'])
            ->assertJsonValidationErrors('payment_qr');
        $this->putJson("/api/rental-properties/{$room->property_id}", ['payment_qr' => null])
            ->assertOk()
            ->assertJsonPath('data.payment_qr', null);
    }

    public function test_a_cost_paid_from_an_account_is_an_expense_there_and_only_changed_under_rentals(): void
    {
        $room = $this->room();
        $this->pay($this->bill($room)->json('data.id'), 100)->assertCreated();

        $expense = $this->postJson('/api/rental-expenses', [
            'property_id' => $room->property_id, 'category' => 'repair', 'amount' => 20, 'currency_id' => $this->usd->id,
            'spent_on' => '2027-01-20', 'account_id' => $this->aba->id, 'notes' => 'Door lock',
        ])->assertCreated()->assertJsonPath('data.period', '2027-01-01T00:00:00.000000Z');
        $this->postJson('/api/rental-expenses', [
            'property_id' => $room->property_id, 'category' => 'electricity', 'amount' => 60000, 'currency_id' => $this->khr->id,
            'spent_on' => '2027-02-03', 'period' => '2027-01',
        ])->assertCreated()->assertJsonPath('data.transaction_id', null);

        $transaction = Transaction::query()->where('type', 'expense')->sole();
        $this->assertSame(['ABA', 'expense', '20.0000', 'Rental cost · Riverside · Repair · January 2027'], [$transaction->account->name, $transaction->type, $transaction->amount, $transaction->description]);
        $this->deleteJson("/api/transactions/{$transaction->id}")->assertJsonValidationErrors(['amount' => 'rental property cost']);
        $this->getJson('/api/rental-expenses?period=2027-01')->assertJsonCount(2, 'data');

        $this->deleteJson('/api/rental-expenses/'.$expense->json('data.id'))->assertNoContent();
        $this->assertSame(0, Transaction::query()->where('type', 'expense')->count());
    }

    public function test_the_month_shows_profit_and_what_electricity_earned_against_its_bill(): void
    {
        $room = $this->room();
        $billId = $this->bill($room, ['electricity_start' => 1180, 'water_start' => 305, 'electricity_reading' => 1250, 'water_reading' => 313])->json('data.id');
        $this->pay($billId, 100)->assertCreated();
        $this->postJson('/api/rental-expenses', ['property_id' => $room->property_id, 'category' => 'electricity', 'amount' => 60000, 'currency_id' => $this->khr->id, 'spent_on' => '2027-01-25'])->assertCreated();
        $this->postJson('/api/rental-expenses', ['property_id' => $room->property_id, 'category' => 'repair', 'amount' => 20, 'currency_id' => $this->usd->id, 'spent_on' => '2027-01-20'])->assertCreated();

        $this->getJson('/api/rental-summary?period=2027-01')
            ->assertOk()
            ->assertJsonPath('data.0.billed', 148)
            ->assertJsonPath('data.0.received', 100)
            ->assertJsonPath('data.0.costs', 35)
            ->assertJsonPath('data.0.profit', 113)
            ->assertJsonPath('data.0.costs_by_category', ['electricity' => 15, 'repair' => 20])
            ->assertJsonPath('data.0.utilities.electricity', ['charged' => 17.5, 'cost' => 15, 'margin' => 2.5])
            ->assertJsonPath('data.0.utilities.water', ['charged' => 5, 'cost' => null, 'margin' => null]);
    }

    public function test_the_year_report_adds_up_each_month_property_and_room(): void
    {
        $room = $this->room();
        $january = $this->bill($room, ['electricity_start' => 1180, 'water_start' => 305, 'electricity_reading' => 1250, 'water_reading' => 313])->json('data.id');
        $this->bill($room, [], '2027-02')->assertCreated();
        $this->pay($january, 100)->assertCreated();
        $this->postJson('/api/rental-expenses', ['property_id' => $room->property_id, 'category' => 'electricity', 'amount' => 60000, 'currency_id' => $this->khr->id, 'spent_on' => '2027-01-25'])->assertCreated();
        $this->postJson('/api/rental-expenses', ['property_id' => $room->property_id, 'category' => 'repair', 'amount' => 20, 'currency_id' => $this->usd->id, 'spent_on' => '2027-01-27', 'period' => '2027-02'])->assertCreated();

        $report = $this->getJson('/api/rental-report?year=2027')->assertOk();

        $report->assertJsonPath('data.years', [2027])
            ->assertJsonPath('data.currency_id', $this->usd->id)
            ->assertJsonPath('data.totals', ['billed' => 273.5, 'collected' => 100, 'owed' => 173.5, 'costs' => 35, 'profit' => 238.5])
            ->assertJsonPath('data.months.0', ['period' => '2027-01', 'billed' => 148, 'collected' => 100, 'owed' => 48, 'costs' => 15, 'profit' => 133])
            ->assertJsonPath('data.months.1', ['period' => '2027-02', 'billed' => 125.5, 'collected' => 0, 'owed' => 125.5, 'costs' => 20, 'profit' => 105.5])
            ->assertJsonPath('data.months.11.period', '2027-12')
            ->assertJsonPath('data.costs_by_category', ['electricity' => 15, 'repair' => 20])
            ->assertJsonPath('data.utilities.electricity', ['charged' => 17.5, 'cost' => 15, 'margin' => 2.5])
            ->assertJsonPath('data.properties.0.profit', 238.5)
            ->assertJsonPath('data.missing_rate', false);
        // January was due on the 5th and is still part paid; February is not due yet.
        $this->assertSame(
            ['room' => 'Room 3', 'tenant' => 'Dara', 'billed' => 273.5, 'collected' => 100, 'owed' => 173.5, 'bills' => 2, 'paid_on_time' => 0, 'late' => 1],
            collect($report->json('data.rooms.0'))->only(['room', 'tenant', 'billed', 'collected', 'owed', 'bills', 'paid_on_time', 'late'])->all(),
        );
        $this->getJson("/api/rental-report?year=2027&property_id={$room->property_id}")->assertJsonPath('data.totals.profit', 238.5);
        $this->getJson('/api/rental-report?year=2026')->assertJsonPath('data.totals.billed', 0)->assertJsonPath('data.years', [2027, 2026]);
    }

    public function test_the_owner_is_told_when_rent_is_late_and_on_meter_day(): void
    {
        $room = $this->room();
        $this->bill($room, ['electricity_start' => 1180, 'water_start' => 305, 'electricity_reading' => 1250, 'water_reading' => 313])->assertCreated();

        $this->artisan('notifications:generate')->assertSuccessful();
        $this->artisan('notifications:generate')->assertSuccessful();

        $late = Notification::query()->where('type', 'rent_reminder')->sole();
        $this->assertSame('Rent late: Room 3 (Dara)', $late->title);
        $this->assertSame('Dara is 23 days late for January 2027 and still owes $148.00. Riverside · Room 3.', $late->message);
        $telegram = app(TelegramNotificationFormatter::class)->format($late);
        $this->assertStringContainsString('🚨', $telegram);
        $this->assertStringContainsString('Due 5 Jan 2027', $telegram);

        $this->travelTo('2027-02-05');
        $this->artisan('notifications:generate')->assertSuccessful();

        $this->assertSame(
            ['Rent late: Room 3 (Dara)', 'Rent late: Room 3 (Dara)', 'Meter day: Riverside'],
            Notification::query()->where('type', 'rent_reminder')->orderBy('id')->pluck('title')->all(),
        );
        $this->assertStringContainsString('1 room needs a bill for February 2027: Room 3.', Notification::query()->latest('id')->value('message'));
    }

    public function test_the_owner_is_told_on_telegram_when_a_payment_is_recorded(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        NotificationPreference::query()->create(['user_id' => $this->user->id, 'telegram_enabled' => true, 'telegram_chat_id' => '5551234']);
        $billId = $this->bill($this->room())->json('data.id');

        $this->pay($billId, 100)->assertCreated();
        $this->pay($billId, 25.5)->assertCreated();

        $notifications = Notification::query()->where('type', 'rent_payment')->orderBy('id')->get();
        $this->assertSame([
            'Dara paid $100.00 for January 2027 into ABA. Still owes $25.50.',
            'Dara paid $25.50 for January 2027 into ABA. The bill is paid in full.',
        ], $notifications->pluck('message')->all());
        $sent = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))
            ->map(fn (array $pair): string => $pair[0]['text'])->values();
        $this->assertStringContainsString('Rent received  +$100.00', $sent[0]);
        $this->assertStringContainsString('January 2027 · paid $100.00 of $125.50', $sent[0]);
        $this->assertStringContainsString('Still owes <b>$25.50</b>', $sent[0]);
        $this->assertStringContainsString('Paid in full', $sent[1]);
    }

    public function test_a_rent_payment_is_changed_on_its_bill_not_as_a_transaction(): void
    {
        $billId = $this->bill($this->room())->json('data.id');
        $paymentId = $this->pay($billId, 50)->json('data.id');
        $transaction = Transaction::query()->sole();

        $this->putJson("/api/transactions/{$transaction->id}", ['amount' => 60])->assertJsonValidationErrors(['amount' => 'rent payment']);
        $this->deleteJson("/api/transactions/{$transaction->id}")->assertJsonValidationErrors('amount');

        $this->deleteJson("/api/rental-payments/{$paymentId}")->assertNoContent();
        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_deleting_a_bill_takes_its_payments_out_of_the_accounts(): void
    {
        $billId = $this->bill($this->room())->json('data.id');
        $this->pay($billId, 50)->assertCreated();

        $this->deleteJson("/api/rental-bills/{$billId}")->assertNoContent();

        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_a_room_has_one_tenant_at_a_time(): void
    {
        $room = $this->room();

        $this->postJson('/api/rental-tenants', ['room_id' => $room->id, 'name' => 'Sokha', 'move_in_date' => '2027-01-10'])
            ->assertJsonValidationErrors(['move_in_date' => 'Dara lives in this room then']);

        $dara = $room->tenants()->sole();
        $this->putJson("/api/rental-tenants/{$dara->id}", ['move_out_date' => '2027-01-09'])->assertOk();
        $this->postJson('/api/rental-tenants', ['room_id' => $room->id, 'name' => 'Sokha', 'move_in_date' => '2027-01-10', 'deposit_amount' => 120])
            ->assertCreated();
        $this->assertSame('Sokha', $room->refresh()->currentTenant->name);
    }

    public function test_a_tenant_who_moves_in_today_lives_there_today_and_gets_the_bill(): void
    {
        $room = $this->room();
        $dara = $room->tenants()->sole();
        $this->putJson("/api/rental-tenants/{$dara->id}", ['move_out_date' => '2027-01-27'])->assertOk();
        $this->postJson('/api/rental-tenants', ['room_id' => $room->id, 'name' => 'Sokha', 'move_in_date' => '2027-01-28'])->assertCreated();

        $this->getJson('/api/rental-properties')->assertJsonPath('data.0.rooms.0.current_tenant.name', 'Sokha');
        $this->bill($room)->assertJsonPath('data.tenant.name', 'Sokha');
    }

    public function test_nobody_else_can_see_or_use_an_owners_rentals(): void
    {
        $room = $this->room();
        $billId = $this->bill($room)->json('data.id');
        $property = $room->property;

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/rental-properties')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/rental-bills')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/rental-properties/{$property->id}")->assertNotFound();
        $this->getJson("/api/rental-rooms/{$room->id}")->assertNotFound();
        $this->deleteJson("/api/rental-bills/{$billId}")->assertNotFound();
        $this->postJson('/api/rental-tenants', ['room_id' => $room->id, 'name' => 'Intruder', 'move_in_date' => '2027-01-01'])
            ->assertJsonValidationErrors('room_id');
        $this->postJson('/api/rental-bills', ['room_id' => $room->id, 'period' => '2027-02'])->assertJsonValidationErrors('room_id');
        $this->postJson('/api/rental-bills/batch', ['property_id' => $property->id, 'period' => '2027-02', 'rooms' => [['room_id' => $room->id]]])
            ->assertJsonValidationErrors('property_id');
        $this->postJson('/api/rental-payments', ['bill_id' => $billId, 'amount' => 1, 'paid_on' => '2027-01-28', 'account_id' => $this->aba->id])
            ->assertJsonValidationErrors(['bill_id', 'account_id']);
        $this->getJson("/api/rental-report?year=2027&property_id={$property->id}")->assertJsonValidationErrors('property_id');
        $this->getJson('/api/rental-report?year=2027')->assertOk()->assertJsonPath('data.totals.billed', 0)->assertJsonCount(0, 'data.rooms');
    }

    /** A room in a property that charges rent in dollars and electricity and water in riel, with Dara living there. */
    private function room(array $roomValues = []): RentalRoom
    {
        $propertyId = $this->postJson('/api/rental-properties', [
            'name' => 'Riverside',
            'currency_id' => $this->usd->id,
            'account_id' => $this->aba->id,
            'utility_currency_id' => $this->khr->id,
            'electricity_rate' => 1000,
            'water_rate' => 2500,
            'fees' => [
                ['name' => 'Trash', 'amount' => 2000, 'currency_id' => $this->khr->id],
                ['name' => 'Wi-Fi', 'amount' => 5, 'currency_id' => $this->usd->id],
            ],
        ])->assertCreated()->json('data.id');
        $roomId = $this->postJson('/api/rental-rooms', ['property_id' => $propertyId, 'name' => 'Room 3', 'rent_amount' => 120, ...$roomValues])
            ->assertCreated()->json('data.id');
        $this->postJson('/api/rental-tenants', ['room_id' => $roomId, 'name' => 'Dara', 'phone' => '012 345 678', 'move_in_date' => '2026-12-01', 'deposit_amount' => 120])
            ->assertCreated();

        return RentalRoom::query()->with('property')->findOrFail($roomId);
    }

    /** A second room in the same property, rent $100, with Vanna living there. */
    private function otherRoom(RentalRoom $room): RentalRoom
    {
        $roomId = $this->postJson('/api/rental-rooms', ['property_id' => $room->property_id, 'name' => 'Room 4', 'rent_amount' => 100])
            ->assertCreated()->json('data.id');
        $this->postJson('/api/rental-tenants', ['room_id' => $roomId, 'name' => 'Vanna', 'move_in_date' => '2026-12-01'])->assertCreated();

        return RentalRoom::query()->findOrFail($roomId);
    }

    /** @param array<string, mixed> $values */
    private function bill(RentalRoom $room, array $values = [], string $period = '2027-01'): TestResponse
    {
        return $this->postJson('/api/rental-bills', ['room_id' => $room->id, 'period' => $period, ...$values]);
    }

    private function pay(int $billId, float $amount, ?FinancialAccount $account = null): TestResponse
    {
        return $this->postJson('/api/rental-payments', [
            'bill_id' => $billId, 'amount' => $amount, 'paid_on' => '2027-01-28', 'account_id' => ($account ?? $this->aba)->id,
        ]);
    }
}
