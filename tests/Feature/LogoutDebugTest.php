<?php

namespace Tests\Feature;

use Tests\TestCase;
use Laravel\Sanctum\PersonalAccessToken;

class LogoutDebugTest extends TestCase
{
    public function test_logout_step_by_step(): void
    {
        // Login
        $loginRes = $this->postJson('/api/v1/auth/login', [
            'email' => 'piseth@sbs.com',
            'password' => 'admin123',
        ]);

        $loginRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['token']]);

        $token = $loginRes->json('data.token');

        $this->assertIsString($token);
        $this->assertNotEmpty($token);

        // Extract Sanctum token ID
        $tokenId = explode('|', $token, 2)[0];

        // Verify token works
        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // Logout
        $this->withToken($token)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        // Verify token was deleted
        $this->assertFalse(
            PersonalAccessToken::where('id', (int) $tokenId)->exists()
        );

        // Clear cached authentication guard
        $this->app['auth']->forgetGuards();

        // Verify token can no longer authenticate
        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }
}
