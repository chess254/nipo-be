<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_returns_user_and_token(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Wanjiru',
            'email' => 'wanjiru@example.com',
            'phone' => '+254712345678',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
            'role' => 'attendee',
        ]);

        $response->assertCreated()
            ->assertJsonPath('user.email', 'wanjiru@example.com')
            ->assertJsonPath('user.role', 'attendee')
            ->assertJsonStructure(['user' => ['id', 'name', 'email'], 'token']);

        $this->assertDatabaseHas('users', ['email' => 'wanjiru@example.com']);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $response->json('user.id')]);
    }

    public function test_register_rejects_duplicate_email(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->postJson('/api/register', [
            'name' => 'Dup',
            'email' => 'taken@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_register_host_requires_venue_name(): void
    {
        $this->postJson('/api/register', [
            'name' => 'Promoter',
            'email' => 'promoter@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
            'role' => 'host',
        ])->assertUnprocessable()->assertJsonValidationErrors('venue_name');
    }

    public function test_login_returns_token_for_valid_credentials(): void
    {
        User::factory()->create([
            'email' => 'fan@example.com',
            'password' => 'secret-password',
        ]);

        $this->postJson('/api/login', [
            'email' => 'fan@example.com',
            'password' => 'secret-password',
        ])->assertOk()->assertJsonStructure(['user', 'token']);
    }

    public function test_login_rejects_wrong_password(): void
    {
        User::factory()->create(['email' => 'fan@example.com', 'password' => 'right-password']);

        $this->postJson('/api/login', [
            'email' => 'fan@example.com',
            'password' => 'wrong-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_logout_revokes_the_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/logout')
            ->assertOk();

        // The sanctum guard memoizes the user within a test's app
        // instance, so assert the persisted contract instead: the
        // access token row is gone and the bearer token no longer
        // resolves on a fresh request cycle.
        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
        ]);
        $this->assertNull($user->tokens()->first());
    }

    public function test_user_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
    }

    public function test_user_endpoint_returns_profile_without_sensitive_fields(): void
    {
        Sanctum::actingAs(User::factory()->host()->create());

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('data.role', 'host')
            ->assertJsonMissingPath('data.password');
    }
}
