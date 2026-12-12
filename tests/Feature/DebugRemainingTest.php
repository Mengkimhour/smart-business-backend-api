<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Product;
use Tests\TestCase;

class DebugRemainingTest extends TestCase
{
    public function test_logout_debug(): void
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

        // Verify authentication
        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // Logout
        $this->withToken($token)
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        // Clear cached authentication guard
        $this->app['auth']->forgetGuards();

        // Verify token is no longer valid
        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_product_crud_debug(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $res = $this->postJson('/api/v1/products', [
            'name' => 'Test Item',
            'sku' => 'SKU-T1',
            'category_id' => 1,
            'cost_price' => 1,
            'selling_price' => 2.5,
            'stock' => 7,
        ]);

        $res->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sku', 'SKU-T1')
            ->assertJsonPath('data.name', 'Test Item');
    }

    public function test_isolation_debug(): void
    {
        $other = Business::create([
            'name' => 'Other Shop',
        ]);

        $foreign = Product::withoutGlobalScopes()->create([
            'business_id' => $other->id,
            'name' => 'Foreign',
            'sku' => 'F-1',
            'cost_price' => 1,
            'selling_price' => 2,
        ]);

        $this->actingAsRole('sokha@sbs.com');

        $this->getJson("/api/v1/products/{$foreign->id}")
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    public function test_role_delete_debug(): void
    {
        $admin = $this->actingAsRole('sokha@sbs.com');

        // System roles must not be deleted
        $this->deleteJson("/api/v1/roles/{$admin->role_id}")
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'System roles cannot be deleted.'
            );

        // Users must not be allowed to delete their own accounts
        $this->deleteJson("/api/v1/users/{$admin->id}")
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'You cannot delete your own account.'
            );
    }
}
