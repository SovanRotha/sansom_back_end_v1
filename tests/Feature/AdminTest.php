<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\Notification;
use App\Models\Transaction;
use App\Models\TransactionImport;
use App\Models\User;
use App\Services\AppControls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['getJson', '/api/admin/overview'])]
    #[TestWith(['getJson', '/api/admin/users'])]
    #[TestWith(['deleteJson', '/api/admin/users/1'])]
    #[TestWith(['putJson', '/api/admin/users/1/password'])]
    #[TestWith(['getJson', '/api/admin/imports'])]
    #[TestWith(['postJson', '/api/admin/notifications'])]
    #[TestWith(['patchJson', '/api/admin/controls'])]
    public function test_only_admins_reach_the_admin_routes(string $method, string $path): void
    {
        $this->{$method}($path)->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());

        $this->{$method}($path)->assertForbidden();
    }

    public function test_a_person_cannot_make_themselves_an_admin(): void
    {
        Sanctum::actingAs($user = User::factory()->create());

        $this->putJson("/api/users/{$user->id}", ['name' => 'New name', 'is_admin' => true, 'blocked_at' => null])->assertOk();

        $this->assertSame('New name', $user->refresh()->name);
        $this->assertFalse($user->isAdmin());
    }

    public function test_a_person_cannot_read_or_change_someone_elses_login(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'password123']);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/users/{$admin->id}")->assertNotFound();
        $this->putJson("/api/users/{$admin->id}", ['password' => 'stolen-password'])->assertNotFound();

        $this->assertTrue(Hash::check('password123', $admin->refresh()->password));
    }

    public function test_the_user_list_can_be_searched_and_shows_counts_without_amounts(): void
    {
        $person = User::factory()->create(['name' => 'Sok Dara', 'email' => 'sok@example.com']);
        User::factory()->create(['name' => 'Chan Vy', 'email' => 'vy@example.com']);
        $this->transactionFor($person, 'Private dinner', 43.21);
        $person->createToken('phone')->accessToken->forceFill(['last_used_at' => '2026-12-01 08:30:00'])->save();
        Sanctum::actingAs(User::factory()->admin()->create(['name' => 'The admin']));

        $response = $this->getJson('/api/admin/users?search=SOK')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'sok@example.com')
            ->assertJsonPath('data.0.last_active_at', '2026-12-01T08:30:00.000000Z')
            ->assertJsonPath('data.0.counts.transactions', 1);

        $this->assertStringNotContainsString('Private dinner', $response->getContent());
        $this->assertStringNotContainsString('43.21', $response->getContent());
        $this->getJson('/api/admin/users?search=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/users?status=admin')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_blocking_signs_a_person_out_and_stops_new_sign_ins(): void
    {
        $person = User::factory()->create(['password' => 'password123']);
        $person->createToken('api-token');
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->patchJson("/api/admin/users/{$person->id}", ['is_blocked' => true])->assertOk()->assertJsonPath('data.is_blocked', true);

        $this->assertSame(0, $person->tokens()->count());
        $this->postJson('/api/login', ['email' => $person->email, 'password' => 'password123'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'This account is blocked.']);

        $this->patchJson("/api/admin/users/{$person->id}", ['is_blocked' => false])->assertOk();
        $this->postJson('/api/login', ['email' => $person->email, 'password' => 'password123'])->assertOk();
    }

    public function test_a_blocked_person_cannot_use_a_token_that_is_left(): void
    {
        Sanctum::actingAs(User::factory()->blocked()->create());

        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_admins_cannot_lock_themselves_out(): void
    {
        Sanctum::actingAs($admin = User::factory()->admin()->create());

        $this->patchJson("/api/admin/users/{$admin->id}", ['is_admin' => false])->assertUnprocessable();
        $this->patchJson("/api/admin/users/{$admin->id}", ['is_blocked' => true])->assertUnprocessable();
        $this->deleteJson("/api/admin/users/{$admin->id}")->assertUnprocessable();

        $this->assertTrue($admin->refresh()->isAdmin());
    }

    public function test_an_admin_can_set_a_password_and_old_sessions_end(): void
    {
        $person = User::factory()->create();
        $person->createToken('api-token');
        $token = User::factory()->admin()->create()->createToken('api-token')->plainTextToken;

        $this->withToken($token)->putJson("/api/admin/users/{$person->id}/password", ['password' => 'short'])->assertJsonValidationErrors('password');
        $this->withToken($token)->putJson("/api/admin/users/{$person->id}/password", ['password' => 'a-new-password'])->assertOk();

        $this->assertTrue(Hash::check('a-new-password', $person->refresh()->password));
        $this->assertSame(0, $person->tokens()->count());
    }

    public function test_an_admin_stays_signed_in_after_changing_their_own_password(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->createToken('other device');
        $token = $admin->createToken('api-token')->plainTextToken;

        $this->withToken($token)->putJson("/api/admin/users/{$admin->id}/password", ['password' => 'a-new-password'])->assertOk();

        $this->assertSame(['api-token'], $admin->tokens()->pluck('name')->all());
    }

    public function test_deleting_a_person_removes_their_records(): void
    {
        $person = User::factory()->create();
        $transaction = $this->transactionFor($person, 'Lunch', 5);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->deleteJson("/api/admin/users/{$person->id}")->assertNoContent();

        $this->assertModelMissing($person);
        $this->assertModelMissing($transaction);
    }

    public function test_the_overview_counts_activity_and_compares_it_with_the_period_before(): void
    {
        $this->travelTo('2026-12-20 05:00:00');
        $person = User::factory()->create(['name' => 'Sok Dara', 'created_at' => now()->subDays(3)]);
        $transaction = $this->transactionFor($person, 'Private dinner', 43.21);
        // Still 19 December in UTC, but already the 20th in Cambodia.
        $this->transactionFor($person, 'Breakfast', 5)->forceFill(['created_at' => '2026-12-19 18:00:00'])->save();
        $this->transactionFor($person, 'Long ago', 5)->forceFill(['created_at' => '2026-12-10 05:00:00'])->save();
        $import = $this->uploadFor($person, $transaction->account_id, 'completed');
        $import->importedTransactions()->create(['raw_data' => '{}', 'status' => 'imported', 'transaction_id' => $transaction->id]);
        $this->uploadFor($person, $transaction->account_id, 'review');
        $conversation = $person->aiConversations()->create(['title' => 'Private question']);
        $conversation->messages()->create(['role' => 'user', 'content' => 'Private question', 'created_at' => now()]);
        $conversation->messages()->create(['role' => 'assistant', 'content' => 'Private answer', 'created_at' => now()]);
        Sanctum::actingAs(User::factory()->admin()->create(['created_at' => now()->subYear()]));

        $response = $this->getJson('/api/admin/overview?days=7')
            ->assertOk()
            ->assertJsonPath('data.people', ['total' => 2, 'blocked' => 0, 'new' => 1])
            ->assertJsonPath('data.active_people', ['current' => 1, 'previous' => 1])
            ->assertJsonPath('data.activity.transactions', ['current' => 2, 'previous' => 1])
            ->assertJsonPath('data.activity.uploads.current', 2)
            ->assertJsonPath('data.activity.ai_questions.current', 1)
            ->assertJsonPath('data.transaction_kinds.expense', 2)
            ->assertJsonPath('data.transactions_from_uploads', 1)
            ->assertJsonPath('data.upload_results', ['saved' => 1, 'not_saved' => 1, 'failed' => 0])
            ->assertJsonPath('data.features.ai', 1)
            ->assertJsonPath('data.features.goals', 0)
            ->assertJsonPath('data.currencies', [['name' => 'USD', 'accounts' => 3]])
            ->assertJsonPath('data.most_active', [['id' => $person->id, 'name' => 'Sok Dara', 'actions' => 5]])
            ->assertJsonCount(7, 'data.days')
            ->assertJsonPath('data.days.6', ['date' => '2026-12-20', 'people' => 2, 'active_people' => 1, 'transactions' => 2, 'uploads' => 2, 'ai_questions' => 1])
            ->assertJsonPath('data.days.0.people', 1)
            // Sunday from 00:00 to 03:00 in Cambodia, and from 12:00 to 15:00.
            ->assertJsonPath('data.times.6.0', 1)
            ->assertJsonPath('data.times.6.4', 4);

        $this->assertStringNotContainsString('Private', $response->getContent());
        $this->assertStringNotContainsString('43.21', $response->getContent());
        $this->getJson('/api/admin/overview')->assertOk()->assertJsonCount(30, 'data.days');
        $this->getJson('/api/admin/overview?days=5000')->assertJsonValidationErrors('days');
    }

    public function test_a_message_goes_to_everyone_who_is_not_blocked(): void
    {
        $person = User::factory()->create();
        $blocked = User::factory()->blocked()->create();
        Sanctum::actingAs($admin = User::factory()->admin()->create());

        $this->postJson('/api/admin/notifications', ['user_id' => null, 'title' => 'New version', 'message' => 'Update the app.'])
            ->assertCreated()
            ->assertJsonPath('data.sent', 2);
        $this->postJson('/api/admin/notifications', ['user_id' => $person->id, 'title' => 'Hello', 'message' => 'Only for you.'])
            ->assertCreated()
            ->assertJsonPath('data.sent', 1);

        $this->assertSame(2, Notification::query()->where('user_id', $person->id)->count());
        $this->assertSame(1, Notification::query()->where('user_id', $admin->id)->count());
        $this->assertSame(0, Notification::query()->where('user_id', $blocked->id)->count());
    }

    #[TestWith(['ai_enabled', '/api/ai/chat', 'The AI assistant is turned off'])]
    #[TestWith(['ai_enabled', '/api/ai/insights/generate', 'The AI assistant is turned off'])]
    #[TestWith(['import_enabled', '/api/transaction-imports/analyze', 'Uploading receipts and files is turned off'])]
    #[TestWith(['registration_enabled', '/api/register', 'New accounts can’t be created'])]
    public function test_a_switched_off_part_explains_itself(string $control, string $path, string $message): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->patchJson('/api/admin/controls', [$control => false])->assertOk()->assertJsonPath("data.{$control}", false);
        $this->getJson('/api/app-status')->assertOk()->assertJsonPath("data.{$control}", false);

        Sanctum::actingAs(User::factory()->create());

        $this->assertStringContainsString($message, $this->postJson($path)->assertForbidden()->json('message'));
    }

    public function test_maintenance_stops_everyone_except_admins(): void
    {
        Sanctum::actingAs($admin = User::factory()->admin()->create());
        $this->patchJson('/api/admin/controls', ['maintenance_enabled' => true, 'maintenance_message' => 'Back at 9 pm.'])->assertOk();

        $this->getJson('/api/transactions')->assertOk();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/transactions')->assertServiceUnavailable()->assertJsonPath('message', 'Back at 9 pm.');
        $this->postJson('/api/logout')->assertOk();
    }

    public function test_the_app_works_before_the_controls_table_exists(): void
    {
        Schema::drop('app_settings');

        $this->getJson('/api/app-status')->assertOk()->assertJsonPath('data', AppControls::DEFAULTS);
    }

    public function test_the_command_gives_and_takes_admin_access(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);

        $this->artisan('admin:grant', ['email' => 'owner@example.com'])->assertSuccessful();
        $this->assertTrue($user->refresh()->isAdmin());

        $this->artisan('admin:grant', ['email' => 'owner@example.com', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($user->refresh()->isAdmin());

        $this->artisan('admin:grant', ['email' => 'nobody@example.com'])->assertFailed();
    }

    private function uploadFor(User $user, int $accountId, string $status): TransactionImport
    {
        $import = TransactionImport::query()->create([
            'user_id' => $user->id,
            'account_id' => $accountId,
            'file_name' => 'receipt.jpg',
            'file_type' => 'image/jpeg',
            'status' => $status,
        ]);
        $import->forceFill(['created_at' => now()])->save();

        return $import;
    }

    private function transactionFor(User $user, string $description, float $amount): Transaction
    {
        $currency = Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);
        $account = FinancialAccount::query()->create([
            'user_id' => $user->id,
            'name' => 'Cash',
            'account_type' => 'cash',
            'currency_id' => $currency->id,
            'opening_balance' => 100,
            'opening_balance_date' => '2026-01-01',
        ]);

        return Transaction::query()->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'currency_id' => $currency->id,
            'amount' => $amount,
            'type' => 'expense',
            'description' => $description,
            'transaction_date' => now(),
        ]);
    }
}
