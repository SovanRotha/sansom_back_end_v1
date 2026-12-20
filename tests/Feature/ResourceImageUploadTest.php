<?php

namespace Tests\Feature;

use App\Models\FinancialInstitution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResourceImageUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_financial_institution_logo_can_be_uploaded_and_removed(): void
    {
        Storage::fake('public');
        Sanctum::actingAs(User::factory()->create());

        $institution = FinancialInstitution::query()->create([
            'name' => 'North Bank',
        ]);

        $response = $this->post(
            "/api/financial-institutions/{$institution->id}/logo",
            ['logo' => UploadedFile::fake()->image('north-bank.png')],
            ['Accept' => 'application/json'],
        )->assertOk();

        $path = $response->json('data.logo');
        Storage::disk('public')->assertExists($path);

        $this->deleteJson("/api/financial-institutions/{$institution->id}/logo")
            ->assertOk()
            ->assertJsonPath('data.logo', null);

        Storage::disk('public')->assertMissing($path);
    }

    public function test_profile_image_upload_rejects_non_image_files(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($user = User::factory()->create());
        $profile = $user->profile()->create();

        $this->post(
            "/api/user-profiles/{$profile->id}/avatar",
            ['avatar' => UploadedFile::fake()->create('profile.svg', 10, 'image/svg+xml')],
            ['Accept' => 'application/json'],
        )->assertUnprocessable()
            ->assertJsonValidationErrors('avatar');
    }

    public function test_profile_image_can_be_uploaded(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($user = User::factory()->create());
        $profile = $user->profile()->create();

        $response = $this->post(
            "/api/user-profiles/{$profile->id}/avatar",
            ['avatar' => UploadedFile::fake()->image('profile.webp')],
            ['Accept' => 'application/json'],
        )->assertOk();

        Storage::disk('public')->assertExists($response->json('data.avatar'));
    }
}
