<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_has_one_profile(): void
    {
        $user = User::factory()->create();
        $profile = UserProfile::query()->create([
            'user_id' => $user->id,
            'phone_number' => '0123456789',
            'date_of_birth' => '2000-01-01',
            'gender' => 'other',
            'avatar' => 'avatars/test.jpg',
        ]);

        $this->assertTrue($user->profile->is($profile));
        $this->assertTrue($profile->user->is($user));
    }

    public function test_deleting_a_user_deletes_their_profile(): void
    {
        $user = User::factory()->create();
        $profile = UserProfile::query()->create([
            'user_id' => $user->id,
        ]);

        $user->delete();

        $this->assertDatabaseMissing('user_profiles', ['id' => $profile->id]);
    }
}
