<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\InventoryTransfer;
use App\Models\Product;
use Tests\TestCase;

class InventoryTransferTest extends TestCase
{
    /**
     * Get the default demo business and its two branches.
     */
    private function getBranches(): array
    {
        $business = Business::firstOrFail();

        return [
            $business,
            Branch::where('business_id', $business->id)
                ->where('code', 'PP-01')
                ->firstOrFail(),
            Branch::where('business_id', $business->id)
                ->where('code', 'SR-01')
                ->firstOrFail(),
        ];
    }

    /**
     * Create a separate business with its own branch and product.
     */
    private function createOtherBusiness(): array
    {
        $business = Business::create([
            'name' => 'Other Test Business',
            'currency' => 'USD',
        ]);

        $branch = Branch::create([
            'business_id' => $business->id,
            'name' => 'Other Business Branch',
            'code' => 'OTHER-01',
            'status' => 'active',
        ]);

        $product = Product::create([
            'business_id' => $business->id,
            'name' => 'Other Business Product',
            'sku' => 'OTHER-SKU-001',
            'unit' => 'pcs',
            'cost_price' => 1,
            'selling_price' => 2,
            'status' => 'active',
        ]);

        return [$business, $branch, $product];
    }

    /**
     * Build a standard transfer payload.
     */
    private function makePayload(
        Product $product,
        Branch $from,
        Branch $to,
        string $quantity = '5.000'
    ): array {
        return [
            'from_branch_id' => $from->id,
            'to_branch_id' => $to->id,
            'note' => 'Automated transfer test',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                ],
            ],
        ];
    }

    /**
     * Get stock quantity for a specific branch and product.
     */
    private function stockAt(
        int $businessId,
        int $branchId,
        int $productId
    ): string {
        $quantity = Inventory::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->value('quantity');

        return $quantity === null
            ? '0.000'
            : (string) $quantity;
    }

    /*
    |--------------------------------------------------------------------------
    | Successful Transfer Tests
    |--------------------------------------------------------------------------
    */

    public function test_transfer_moves_stock_and_creates_two_movements(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [$business, $from, $to] = $this->getBranches();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $beforeSource = $this->stockAt(
            $business->id,
            $from->id,
            $product->id
        );

        $beforeDestination = $this->stockAt(
            $business->id,
            $to->id,
            $product->id
        );

        $response = $this->postJson(
            '/api/v1/inventory/transfers',
            $this->makePayload($product, $from, $to, '5.000')
        );

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.from_branch_id', $from->id)
            ->assertJsonPath('data.to_branch_id', $to->id);

        $transferId = $response->json('data.id');

        $this->assertNotNull($transferId);

        $this->assertSame(
            0,
            bccomp(
                bcsub($beforeSource, '5.000', 3),
                $this->stockAt(
                    $business->id,
                    $from->id,
                    $product->id
                ),
                3
            )
        );

        $this->assertSame(
            0,
            bccomp(
                bcadd($beforeDestination, '5.000', 3),
                $this->stockAt(
                    $business->id,
                    $to->id,
                    $product->id
                ),
                3
            )
        );

        $transfer = InventoryTransfer::with('items')
            ->findOrFail($transferId);

        $this->assertCount(1, $transfer->items);

        $movements = InventoryMovement::withoutGlobalScopes()
            ->where('source_type', InventoryTransfer::class)
            ->where('source_id', $transferId)
            ->orderBy('type')
            ->get();

        $this->assertCount(2, $movements);

        $this->assertDatabaseHas('inventory_movements', [
            'business_id' => $business->id,
            'branch_id' => $from->id,
            'product_id' => $product->id,
            'type' => 'out',
            'source_type' => InventoryTransfer::class,
            'source_id' => $transferId,
        ]);

        $this->assertDatabaseHas('inventory_movements', [
            'business_id' => $business->id,
            'branch_id' => $to->id,
            'product_id' => $product->id,
            'type' => 'in',
            'source_type' => InventoryTransfer::class,
            'source_id' => $transferId,
        ]);

        $this->getJson("/api/v1/inventory/transfers/{$transferId}")
            ->assertOk()
            ->assertJsonPath('data.id', $transferId);

        $this->getJson('/api/v1/inventory/transfers')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $transferId,
            ]);
    }

    /**
     * Destination inventory should be created when it does not exist.
     */
    public function test_transfer_creates_destination_inventory_when_missing(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [$business, $from, $to] = $this->getBranches();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        Inventory::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('branch_id', $to->id)
            ->where('product_id', $product->id)
            ->delete();

        $this->assertDatabaseMissing('inventory', [
            'business_id' => $business->id,
            'branch_id' => $to->id,
            'product_id' => $product->id,
        ]);

        $response = $this->postJson(
            '/api/v1/inventory/transfers',
            $this->makePayload($product, $from, $to, '5.000')
        );

        $response->assertCreated();

        $this->assertSame(
            0,
            bccomp(
                '5.000',
                $this->stockAt(
                    $business->id,
                    $to->id,
                    $product->id
                ),
                3
            )
        );

        $this->assertDatabaseHas('inventory', [
            'business_id' => $business->id,
            'branch_id' => $to->id,
            'product_id' => $product->id,
            'quantity' => '5.000',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Stock Validation Tests
    |--------------------------------------------------------------------------
    */

    public function test_transfer_rejects_insufficient_stock_without_partial_changes(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [$business, $from, $to] = $this->getBranches();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $beforeSource = $this->stockAt(
            $business->id,
            $from->id,
            $product->id
        );

        $beforeDestination = $this->stockAt(
            $business->id,
            $to->id,
            $product->id
        );

        $transferCount = InventoryTransfer::withoutGlobalScopes()
            ->count();

        $movementCount = InventoryMovement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->count();

        $this->postJson(
            '/api/v1/inventory/transfers',
            $this->makePayload(
                $product,
                $from,
                $to,
                '999999.000'
            )
        )->assertStatus(422);

        $this->assertSame(
            0,
            bccomp(
                $beforeSource,
                $this->stockAt(
                    $business->id,
                    $from->id,
                    $product->id
                ),
                3
            )
        );

        $this->assertSame(
            0,
            bccomp(
                $beforeDestination,
                $this->stockAt(
                    $business->id,
                    $to->id,
                    $product->id
                ),
                3
            )
        );

        $this->assertSame(
            $transferCount,
            InventoryTransfer::withoutGlobalScopes()->count()
        );

        $this->assertSame(
            $movementCount,
            InventoryMovement::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->count()
        );
    }

    public function test_transfer_rejects_same_source_and_destination_branch(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [, $from] = $this->getBranches();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $payload = $this->makePayload(
            $product,
            $from,
            $from,
            '1.000'
        );

        $this->postJson('/api/v1/inventory/transfers', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'to_branch_id',
            ]);
    }

    public function test_transfer_rejects_duplicate_product_lines(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [, $from, $to] = $this->getBranches();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $payload = $this->makePayload($product, $from, $to);

        $payload['items'][] = [
            'product_id' => $product->id,
            'quantity' => '2.000',
        ];

        $this->postJson('/api/v1/inventory/transfers', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.1.product_id',
            ]);
    }

    public function test_transfer_rejects_invalid_quantities(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [, $from, $to] = $this->getBranches();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        foreach (['0', '-1', '1.1234'] as $quantity) {
            $this->postJson(
                '/api/v1/inventory/transfers',
                $this->makePayload(
                    $product,
                    $from,
                    $to,
                    $quantity
                )
            )->assertStatus(422)
                ->assertJsonValidationErrors([
                    'items.0.quantity',
                ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Tenant Isolation Tests
    |--------------------------------------------------------------------------
    */

    public function test_transfer_rejects_foreign_source_branch(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [, , $to] = $this->getBranches();

        [, $foreignBranch] = $this->createOtherBusiness();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $this->postJson('/api/v1/inventory/transfers', [
            'from_branch_id' => $foreignBranch->id,
            'to_branch_id' => $to->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => '1.000',
                ],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors([
                'from_branch_id',
            ]);
    }

    public function test_transfer_rejects_foreign_destination_branch(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [, $from] = $this->getBranches();

        [, $foreignBranch] = $this->createOtherBusiness();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $this->postJson('/api/v1/inventory/transfers', [
            'from_branch_id' => $from->id,
            'to_branch_id' => $foreignBranch->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => '1.000',
                ],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors([
                'to_branch_id',
            ]);
    }

    public function test_transfer_rejects_foreign_business_product(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [, $from, $to] = $this->getBranches();

        [, , $foreignProduct] = $this->createOtherBusiness();

        $this->postJson('/api/v1/inventory/transfers', [
            'from_branch_id' => $from->id,
            'to_branch_id' => $to->id,
            'items' => [
                [
                    'product_id' => $foreignProduct->id,
                    'quantity' => '1.000',
                ],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.product_id',
            ]);
    }

    public function test_business_cannot_view_another_business_transfer(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [$foreignBusiness, $foreignBranch] = $this->createOtherBusiness();

        $secondForeignBranch = Branch::create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Other Business Second Branch',
            'code' => 'OTHER-02',
            'status' => 'active',
        ]);

        $foreignTransfer = InventoryTransfer::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'from_branch_id' => $foreignBranch->id,
            'to_branch_id' => $secondForeignBranch->id,
            'reference' => 'TRF-FOREIGN-001',
            'status' => 'completed',
            'note' => 'Foreign business transfer',
            'created_by' => null,
            'transferred_at' => now(),
        ]);

        $this->getJson(
            "/api/v1/inventory/transfers/{$foreignTransfer->id}"
        )->assertNotFound();
    }

    public function test_business_cannot_see_another_business_transfers_in_list(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [$foreignBusiness, $foreignBranch] = $this->createOtherBusiness();

        $secondForeignBranch = Branch::create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Other Business Second Branch',
            'code' => 'OTHER-02',
            'status' => 'active',
        ]);

        $foreignTransfer = InventoryTransfer::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'from_branch_id' => $foreignBranch->id,
            'to_branch_id' => $secondForeignBranch->id,
            'reference' => 'TRF-FOREIGN-002',
            'status' => 'completed',
            'note' => 'Foreign business transfer',
            'created_by' => null,
            'transferred_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/inventory/transfers')
            ->assertOk();

        $response->assertJsonMissing([
            'id' => $foreignTransfer->id,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Status Tests
    |--------------------------------------------------------------------------
    */

    public function test_transfer_rejects_inactive_branch(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [, $from, $to] = $this->getBranches();

        $to->update([
            'status' => 'inactive',
        ]);

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $this->postJson(
            '/api/v1/inventory/transfers',
            $this->makePayload($product, $from, $to)
        )->assertStatus(422)
            ->assertJsonValidationErrors([
                'to_branch_id',
            ]);
    }

    public function test_transfer_rejects_inactive_product(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        [$business, $from, $to] = $this->getBranches();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $product->update([
            'status' => 'inactive',
        ]);

        $beforeSource = $this->stockAt(
            $business->id,
            $from->id,
            $product->id
        );

        $beforeDestination = $this->stockAt(
            $business->id,
            $to->id,
            $product->id
        );

        $transferCount = InventoryTransfer::withoutGlobalScopes()
            ->count();

        $movementCount = InventoryMovement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->count();

        $this->postJson(
            '/api/v1/inventory/transfers',
            $this->makePayload($product, $from, $to)
        )->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.product_id',
            ]);

        $this->assertSame(
            0,
            bccomp(
                $beforeSource,
                $this->stockAt(
                    $business->id,
                    $from->id,
                    $product->id
                ),
                3
            )
        );

        $this->assertSame(
            0,
            bccomp(
                $beforeDestination,
                $this->stockAt(
                    $business->id,
                    $to->id,
                    $product->id
                ),
                3
            )
        );

        $this->assertSame(
            $transferCount,
            InventoryTransfer::withoutGlobalScopes()->count()
        );

        $this->assertSame(
            $movementCount,
            InventoryMovement::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->count()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Status Filter Tests
    |--------------------------------------------------------------------------
    */

    public function test_transfer_list_rejects_unsupported_status(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $this->getJson('/api/v1/inventory/transfers?status=unknown')
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'status',
            ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Authorization Tests
    |--------------------------------------------------------------------------
    */

    public function test_accountant_cannot_create_inventory_transfer(): void
    {
        $this->actingAsRole('sreyneang@sbs.com');

        [, $from, $to] = $this->getBranches();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $this->postJson(
            '/api/v1/inventory/transfers',
            $this->makePayload($product, $from, $to, '1.000')
        )->assertForbidden();
    }

    public function test_transfer_requires_authentication(): void
    {
        [, $from, $to] = $this->getBranches();

        $product = Product::where('sku', 'SKU-1001')
            ->firstOrFail();

        $this->postJson(
            '/api/v1/inventory/transfers',
            $this->makePayload($product, $from, $to)
        )->assertUnauthorized();
    }
}
