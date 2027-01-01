<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\BusinessSeeder;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

/**
 * Phase 8 - CRUD QA.
 *
 * Tests config-driven CRUD resources, product inventory,
 * stock updates, expenses, users, roles, purchases,
 * inventory branch isolation, and purchase supplier ownership.
 */
class Phase8CrudTest extends BaseTestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            BusinessSeeder::class,
            DemoDataSeeder::class,
        ]);
    }

    public function test_category_brand_supplier_customer_branch_crud(): void
    {
        Sanctum::actingAs(
            User::where('email', 'sokha@sbs.com')->firstOrFail(),
            ['*']
        );

        $flows = [
            'categories' => fn () => [
                'name' => 'QA Category',
                'description' => 'desc',
            ],

            'brands' => fn () => [
                'name' => 'QA Brand',
                'website' => 'https://qa.example.com',
            ],

            'suppliers' => fn () => [
                'name' => 'QA Supplier',
                'contact_name' => 'Bob',
                'email' => 'bob@supplier.com',
                'phone' => '855 111',
            ],

            'customers' => fn () => [
                'name' => 'QA Customer',
                'email' => 'qa@customer.com',
                'phone' => '855 222',
                'type' => 'wholesale',
            ],

            'branches' => fn () => [
                'name' => 'QA Branch',
                'code' => 'QA-01',
                'address' => 'St 1',
                'manager' => 'Alice',
            ],
        ];

        foreach ($flows as $resource => $payload) {
            $data = $payload();

            // CREATE
            $response = $this->postJson(
                "/api/v1/{$resource}",
                $data
            );

            $response->assertStatus(201)
                ->assertJsonPath('success', true);

            $id = $response->json('data.id');

            $this->assertNotNull($id);

            // READ
            $this->getJson("/api/v1/{$resource}/{$id}")
                ->assertOk();

            // UPDATE
            // Preserve required fields such as branch code.
            $updateData = $data;
            $updateData['name'] = 'Updated '.$data['name'];

            $this->putJson(
                "/api/v1/{$resource}/{$id}",
                $updateData
            )->assertOk();

            // DELETE
            $this->deleteJson("/api/v1/{$resource}/{$id}")
                ->assertOk();
        }
    }

    public function test_product_inventory_stock_updates(): void
    {
        Sanctum::actingAs(
            User::where('email', 'sokha@sbs.com')->firstOrFail(),
            ['*']
        );

        $product = Product::firstOrFail();

        $before = (float) $product->fresh()->stock;

        $this->postJson('/api/v1/inventory/adjust', [
            'product_id' => $product->id,
            'type' => 'in',
            'qty' => 5,
            'reason' => 'QA stock adjustment',
        ])->assertOk();

        $this->assertSame(
            $before + 5,
            (float) $product->fresh()->stock,
            'Inventory adjustment should increase stock by five.'
        );
    }

    public function test_expense_crud(): void
    {
        Sanctum::actingAs(
            User::where('email', 'sokha@sbs.com')->firstOrFail(),
            ['*']
        );

        // CREATE
        $response = $this->postJson('/api/v1/expenses', [
            'category' => 'Utilities',
            'amount' => 25,
            'date' => now()->toDateString(),
            'note' => 'QA Expense',
        ]);

        $response->assertStatus(201);

        $id = $response->json('data.id');

        $this->assertNotNull($id);

        // READ
        $this->getJson("/api/v1/expenses/{$id}")
            ->assertOk();

        // UPDATE
        // Expense validation requires category, amount and date.
        $this->putJson("/api/v1/expenses/{$id}", [
            'category' => 'Utilities',
            'amount' => 25,
            'date' => now()->toDateString(),
            'note' => 'Updated QA Expense',
        ])->assertOk();

        // An approved expense is part of the reports. It must be rejected before it can be deleted.
        $this->deleteJson("/api/v1/expenses/{$id}")->assertStatus(409);
        $this->putJson("/api/v1/expenses/{$id}", [
            'category' => 'Utilities', 'amount' => 25, 'date' => now()->toDateString(), 'status' => 'rejected',
        ])->assertOk();

        // DELETE
        $this->deleteJson("/api/v1/expenses/{$id}")
            ->assertOk();
    }

    public function test_user_crud(): void
    {
        Sanctum::actingAs(
            User::where('email', 'sokha@sbs.com')->firstOrFail(),
            ['*']
        );

        $role = Role::firstOrFail();

        // CREATE
        $response = $this->postJson('/api/v1/users', [
            'name' => 'QA User',
            'email' => 'qa-user@example.com',
            'password' => 'password',
            'role_id' => $role->id,
        ]);

        $response->assertStatus(201);

        $id = $response->json('data.id');

        $this->assertNotNull($id);

        // READ
        $this->getJson("/api/v1/users/{$id}")
            ->assertOk();

        // UPDATE
        // User validation requires name, email and role_id.
        $this->putJson("/api/v1/users/{$id}", [
            'name' => 'Updated QA User',
            'email' => 'qa-user@example.com',
            'role_id' => $role->id,
        ])->assertOk();

        // DELETE
        $this->deleteJson("/api/v1/users/{$id}")
            ->assertOk();
    }

    public function test_role_crud(): void
    {
        Sanctum::actingAs(
            User::where('email', 'sokha@sbs.com')->firstOrFail(),
            ['*']
        );

        $response = $this->postJson('/api/v1/roles', [
            'name' => 'QA Role',
            'description' => 'QA role',
        ]);

        $response->assertStatus(201);

        $id = $response->json('data.id');

        $this->getJson("/api/v1/roles/{$id}")
            ->assertOk();

        $this->putJson("/api/v1/roles/{$id}", [
            'description' => 'Updated QA role',
        ])->assertOk();

        $this->deleteJson("/api/v1/roles/{$id}")
            ->assertOk();

        $this->getJson("/api/v1/roles/{$id}")
            ->assertStatus(404);
    }

    public function test_purchase_crud_and_receive(): void
    {
        Sanctum::actingAs(
            User::where('email', 'sokha@sbs.com')->firstOrFail(),
            ['*']
        );

        $product = Product::firstOrFail();
        $supplier = Supplier::firstOrFail();

        // CREATE PURCHASE
        $response = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 5,
                    'cost' => 2.0,
                ],
            ],
        ]);

        $response
            ->assertStatus(201)
            ->assertJsonPath('success', true);

        $id = $response->json('data.id');

        $this->assertNotNull($id);

        $this->assertSame(
            10.0,
            (float) $response->json('data.total'),
            'Purchase total should equal quantity multiplied by cost.'
        );

        $this->assertSame(
            'ordered',
            $response->json('data.status')
        );

        // READ PURCHASE
        $this->getJson("/api/v1/purchases/{$id}")
            ->assertOk()
            ->assertJsonPath(
                'data.number',
                $response->json('data.number')
            );

        // RECEIVE PURCHASE
        $before = (float) $product->fresh()->stock;

        $this->postJson("/api/v1/purchases/{$id}/receive")
            ->assertOk()
            ->assertJsonPath('data.status', 'received');

        $afterFirstReceive = (float) $product->fresh()->stock;

        $this->assertSame(
            $before + 5,
            $afterFirstReceive,
            'Receiving increases stock by the purchased quantity.'
        );

        // RECEIVING THE SAME PURCHASE AGAIN MUST NOT ADD STOCK TWICE.
        $this->postJson("/api/v1/purchases/{$id}/receive")
            ->assertOk()
            ->assertJsonPath('data.status', 'received');

        $this->assertSame(
            $afterFirstReceive,
            (float) $product->fresh()->stock,
            'Receiving an already received purchase must not increase stock again.'
        );

        // RECEIVED PURCHASES CANNOT BE DELETED.
        $this->deleteJson("/api/v1/purchases/{$id}")
            ->assertStatus(422);
    }

    public function test_purchase_rejects_supplier_from_another_business(): void
    {
        $user = User::where(
            'email',
            'sokha@sbs.com'
        )->firstOrFail();

        Sanctum::actingAs($user, ['*']);

        $product = Product::firstOrFail();

        // CREATE A SECOND BUSINESS.
        $otherBusiness = Business::create([
            'name' => 'QA Other Business',
        ]);

        // CREATE A SUPPLIER OWNED BY THE SECOND BUSINESS.
        $foreignSupplier = Supplier::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Foreign QA Supplier',
        ]);

        $this->assertNotSame(
            (int) $user->business_id,
            (int) $foreignSupplier->business_id,
            'The test supplier must belong to a different business.'
        );

        // COUNT ALL PURCHASES, INCLUDING RECORDS HIDDEN BY GLOBAL SCOPES.
        $purchaseCountBefore = Purchase::withoutGlobalScopes()->count();

        // ATTEMPT TO CREATE A PURCHASE WITH THE FOREIGN SUPPLIER.
        $response = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $foreignSupplier->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 5,
                    'cost' => 2.00,
                ],
            ],
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonValidationErrors(['supplier_id']);

        // VERIFY THAT NO PURCHASE WAS CREATED.
        $this->assertSame(
            $purchaseCountBefore,
            Purchase::withoutGlobalScopes()->count(),
            'A purchase with a supplier from another business must not be created.'
        );
    }

    public function test_bulk_delete(): void
    {
        Sanctum::actingAs(
            User::where('email', 'sokha@sbs.com')->firstOrFail(),
            ['*']
        );

        $before = $this->getJson('/api/v1/categories')
            ->json('meta.total');

        // CREATE FIRST CATEGORY
        $aResponse = $this->postJson('/api/v1/categories', [
            'name' => 'BulkA',
        ]);

        $aResponse->assertStatus(201);

        $a = $aResponse->json('data.id');

        // CREATE SECOND CATEGORY
        $bResponse = $this->postJson('/api/v1/categories', [
            'name' => 'BulkB',
        ]);

        $bResponse->assertStatus(201);

        $b = $bResponse->json('data.id');

        $this->assertNotNull($a);
        $this->assertNotNull($b);

        // CORRECT ROUTE: POST /categories/bulk-delete
        $this->postJson('/api/v1/categories/bulk-delete', [
            'ids' => [$a, $b],
        ])->assertOk()
            ->assertJsonPath('data.deleted', 2);

        $after = $this->getJson('/api/v1/categories')
            ->json('meta.total');

        $this->assertSame(
            $before,
            $after,
            'Bulk deleting the two categories should restore the original count.'
        );
    }
}
