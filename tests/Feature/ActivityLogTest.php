<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Currency;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private const MAC_CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const IPHONE_SAFARI = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Mobile/15E148 Safari/604.1';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email' => 'dara@example.com', 'password' => 'secret-pass']);
    }

    /** @return array<string, array{string, array{string, string|null, string|null, string|null}}> */
    public static function devices(): array
    {
        return [
            'a Mac' => [self::MAC_CHROME, ['computer', 'Mac', 'macOS', 'Chrome']],
            'an iPhone' => [self::IPHONE_SAFARI, ['phone', 'iPhone', 'iOS 18.2', 'Safari']],
            'an Android phone' => ['Mozilla/5.0 (Linux; Android 14; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', ['phone', 'Android phone', 'Android 14', 'Chrome']],
            'an Android tablet' => ['Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', ['tablet', 'Android tablet', 'Android 13', 'Chrome']],
            'Windows with Edge' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0', ['computer', 'Windows PC', 'Windows', 'Edge']],
            'a script' => ['curl/8.7.1', ['other', null, null, null]],
        ];
    }

    /** @param  array{string, string|null, string|null, string|null}  $expected */
    #[DataProvider('devices')]
    public function test_a_sign_in_records_the_address_and_the_device(string $agent, array $expected): void
    {
        $this->signIn('secret-pass', $agent)->assertOk();

        $entry = ActivityLog::query()->sole();
        $this->assertSame(['login', $this->user->id, '203.0.113.7'], [$entry->action, $entry->user_id, $entry->ip_address]);
        $this->assertSame($expected, [$entry->device_type, $entry->device_name, $entry->os, $entry->browser]);
    }

    public function test_the_app_names_its_own_phone(): void
    {
        $this->withHeader('X-Sansom-Device', 'type=phone; model=iPhone 15 Pro; os=iOS 18.2; app=Sansom app 1.0')
            ->signIn('secret-pass', 'Sansom/1 CFNetwork/1568 Darwin/24.2.0')->assertOk();

        $entry = ActivityLog::query()->sole();
        $this->assertSame(['phone', 'iPhone 15 Pro', 'iOS 18.2', 'Sansom app 1.0'], [$entry->device_type, $entry->device_name, $entry->os, $entry->browser]);
    }

    public function test_failed_and_blocked_sign_ins_are_logged_with_the_email_tried(): void
    {
        $this->signIn('wrong')->assertUnprocessable();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'x'], $this->onDevice(self::MAC_CHROME))->assertUnprocessable();
        $this->user->forceFill(['blocked_at' => now()])->save();
        $this->signIn('secret-pass')->assertUnprocessable();

        $this->assertSame(
            [['login_failed', $this->user->id, 'dara@example.com'], ['login_failed', null, 'nobody@example.com'], ['login_blocked', $this->user->id, 'dara@example.com']],
            ActivityLog::query()->orderBy('id')->get()->map(fn (ActivityLog $entry): array => [$entry->action, $entry->user_id, $entry->email])->all(),
        );
    }

    public function test_guessing_past_the_limit_is_still_logged(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->signIn('wrong')->assertUnprocessable();
        }

        $this->signIn('wrong')->assertTooManyRequests();

        $entry = ActivityLog::query()->latest('id')->first();
        $this->assertSame(['login_throttled', $this->user->id, 429, 'Too many sign-in attempts'], [$entry->action, $entry->user_id, $entry->status, $entry->label()]);
        $this->assertSame(11, ActivityLog::query()->count());
    }

    public function test_a_change_logs_what_kind_and_which_fields_but_no_values(): void
    {
        Sanctum::actingAs($this->user);
        $usd = Currency::query()->create(['user_id' => $this->user->id, 'code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);

        $goal = $this->postJson('/api/goals', ['name' => 'Secret trip', 'target_amount' => 900, 'currency_id' => $usd->id, 'status' => 'active'], $this->onDevice(self::MAC_CHROME))
            ->assertCreated()->json('data.id');
        $this->getJson('/api/goals')->assertOk();
        $this->patchJson("/api/goals/{$goal}", ['target_amount' => 950], $this->onDevice(self::MAC_CHROME))->assertOk();
        $this->patchJson("/api/goals/{$goal}", ['status' => ''], $this->onDevice(self::MAC_CHROME))->assertUnprocessable();

        $entries = ActivityLog::query()->orderBy('id')->get();
        $this->assertSame(
            [['goals.store', 'goals', $goal, 201], ['goals.update', 'goals', $goal, 200], ['goals.update', 'goals', $goal, 422]],
            $entries->map(fn (ActivityLog $entry): array => [$entry->action, $entry->record_type, $entry->record_id, $entry->status])->all(),
        );
        $this->assertSame(['name', 'target_amount', 'currency_id', 'status'], $entries[0]->fields);
        $this->assertSame('Changed a savings goal', $entries[1]->label());
        $this->assertStringNotContainsString('Secret trip', ActivityLog::query()->get()->toJson());
    }

    public function test_passwords_never_reach_the_log(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin);

        $this->putJson("/api/admin/users/{$this->user->id}/password", ['password' => 'new-secret-1'])->assertSuccessful();

        $entry = ActivityLog::query()->sole();
        $this->assertSame(['PUT admin/users/{user}/password', null, 'Admin: set a person’s password'], [$entry->action, $entry->fields, $entry->label()]);
        $this->assertStringNotContainsString('new-secret-1', $entry->toJson());
    }

    public function test_someone_trying_the_admin_area_is_logged(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/admin/users')->assertForbidden();

        $entry = ActivityLog::query()->sole();
        $this->assertSame(['admin.users.index', 403, 'Was refused: opened the person list'], [$entry->action, $entry->status, $entry->label()]);
    }

    public function test_a_sign_in_on_a_new_device_warns_the_person_once(): void
    {
        $this->signIn('secret-pass', self::MAC_CHROME)->assertOk();
        $this->signIn('secret-pass', self::MAC_CHROME)->assertOk();
        $this->assertSame(0, Notification::query()->count());

        $this->signIn('secret-pass', self::IPHONE_SAFARI)->assertOk();
        $this->signIn('secret-pass', self::IPHONE_SAFARI)->assertOk();

        $warning = Notification::query()->sole();
        $this->assertSame('New sign-in to your account', $warning->title);
        $this->assertSame('Your Sansom account was just signed in on iPhone · iOS 18.2 · Safari (IP 203.0.113.7). If this was not you, change your password now.', $warning->message);
    }

    public function test_admins_read_and_filter_the_log(): void
    {
        $this->signIn('wrong')->assertUnprocessable();
        $this->signIn('secret-pass')->assertOk();
        $this->signIn('secret-pass', self::MAC_CHROME, '198.51.100.20')->assertOk();
        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        $this->getJson('/api/admin/activity')->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_day', ['sign_ins' => 2, 'failed_sign_ins' => 1, 'addresses' => 2])
            ->assertJsonPath('data.0.label', 'Signed in')
            ->assertJsonPath('data.0.device.text', 'Mac · macOS · Chrome')
            ->assertJsonPath('data.0.person.email', 'dara@example.com');
        $this->getJson('/api/admin/activity?kind=failed')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.label', 'Failed sign-in');
        $this->getJson('/api/admin/activity?search=198.51')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson("/api/admin/users/{$this->user->id}")->assertOk()
            ->assertJsonPath('data.last_sign_in.ip_address', '198.51.100.20')
            ->assertJsonPath('data.last_sign_in.device', 'Mac · macOS · Chrome');
    }

    public function test_the_log_is_for_admins_only_and_outlives_a_deleted_person(): void
    {
        $this->signIn('secret-pass')->assertOk();
        Sanctum::actingAs($this->user);
        $this->getJson('/api/admin/activity')->assertForbidden();

        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin);
        $this->deleteJson("/api/admin/users/{$this->user->id}")->assertNoContent();

        $this->getJson('/api/admin/activity?kind=sign_ins')->assertOk()
            ->assertJsonPath('data.0.person', null)
            ->assertJsonPath('data.0.email', 'dara@example.com');
    }

    public function test_entries_older_than_half_a_year_are_removed(): void
    {
        $this->signIn('secret-pass')->assertOk();
        $this->travel(ActivityLog::KEEP_DAYS + 1)->days();
        $this->signIn('secret-pass')->assertOk();

        $this->artisan('model:prune', ['--model' => [ActivityLog::class]])->assertSuccessful();

        $this->assertSame(1, ActivityLog::query()->count());
    }

    private function signIn(string $password, string $agent = self::MAC_CHROME, string $address = '203.0.113.7'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $address])
            ->postJson('/api/login', ['email' => 'dara@example.com', 'password' => $password], $this->onDevice($agent));
    }

    /** @return array<string, string> */
    private function onDevice(string $agent): array
    {
        return ['User-Agent' => $agent];
    }
}
