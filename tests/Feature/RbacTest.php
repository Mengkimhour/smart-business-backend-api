<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use Tests\TestCase;

class RbacTest extends TestCase
{
    /**
     * Sales users cannot access the users module or create products.
     */
    public function test_sales_user_cannot_access_users_module(): void
    {
        $this->actingAsRole('piseth@sbs.com');

        $this->getJson('/api/v1/users')
            ->assertStatus(403)
            ->assertJsonPath(
                'message',
                'You do not have permission to perform this action.'
            );

        $this->postJson('/api/v1/products', [
            'name' => 'X',
            'sku' => 'X-1',
            'cost_price' => 1,
            'selling_price' => 2,
        ])->assertStatus(403);
    }

    /**
     * Sales users can read products.
     */
    public function test_sales_user_can_read_products(): void
    {
        $this->actingAsRole('piseth@sbs.com');

        $this->getJson('/api/v1/products?per_page=5')
            ->assertOk()
            ->assertJsonStructure([
                'data',
                'meta' => [
                    'total',
                    'current_page',
                ],
            ]);
    }

    /**
     * Accountants cannot adjust stock or create sales.
     */
    public function test_accountant_cannot_adjust_stock_or_create_sales(): void
    {
        $this->actingAsRole('sreyneang@sbs.com');

        $this->postJson('/api/v1/inventory/adjust', [
            'product_id' => 1,
            'type' => 'in',
            'qty' => 1,
        ])->assertStatus(403);

        $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => 1,
                    'qty' => 1,
                ],
            ],
            'payment_method' => 'cash',
        ])->assertStatus(403);

        $this->getJson('/api/v1/reports/overview')
            ->assertOk();
    }

    /**
     * Accountants can view payment records.
     *
     * Verify response structure, pagination metadata,
     * and excluded internal fields.
     */
    public function test_accountant_can_view_payments(): void
    {
        $paymentId = $this->createPaymentThroughCheckout();

        $this->actingAsRole('sreyneang@sbs.com');

        $response = $this->getJson('/api/v1/payments')
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    [
                        'id',
                        'business_id',
                        'payable_type',
                        'payable_id',
                        'method',
                        'amount',
                        'currency',
                        'status',
                        'created_at',
                    ],
                ],
                'meta' => [
                    'current_page',
                    'per_page',
                    'total',
                    'last_page',
                ],
            ])
            ->assertJsonPath('success', true)
            ->assertJsonMissingPath('data.0.qr_data')
            ->assertJsonMissingPath('data.0.reviewed_by')
            ->assertJsonMissingPath('data.0.review_notes')
            ->assertJsonMissingPath('data.0.reviewed_at');

        // Seeder may create additional payment records.
        // Do not assume that the total count is exactly one.
        $this->assertGreaterThanOrEqual(
            1,
            $response->json('meta.total')
        );

        // Ensure the payment created by this test is returned.
        $response->assertJsonFragment([
            'id' => $paymentId,
        ]);
    }

    /**
     * Sales users cannot view payment records.
     */
    public function test_sales_user_cannot_view_payments(): void
    {
        $this->actingAsRole('piseth@sbs.com');

        $this->getJson('/api/v1/payments')
            ->assertStatus(403)
            ->assertJsonPath(
                'message',
                'You do not have permission to perform this action.'
            );
    }

    /**
     * Unauthenticated users cannot view payment records.
     */
    public function test_unauthenticated_user_cannot_view_payments(): void
    {
        $this->getJson('/api/v1/payments')
            ->assertUnauthorized();
    }

    /**
     * Accountants can view a specific payment.
     *
     * Verify response structure and excluded internal fields.
     */
    public function test_accountant_can_view_payment_detail(): void
    {
        $paymentId = $this->createPaymentThroughCheckout();

        $this->actingAsRole('sreyneang@sbs.com');

        $this->getJson("/api/v1/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'id',
                    'business_id',
                    'payable_type',
                    'payable_id',
                    'method',
                    'amount',
                    'currency',
                    'status',
                    'created_at',
                ],
            ])
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $paymentId)
            ->assertJsonMissingPath('data.qr_data')
            ->assertJsonMissingPath('data.reviewed_by')
            ->assertJsonMissingPath('data.review_notes')
            ->assertJsonMissingPath('data.reviewed_at');
    }

    /**
     * Accountants receive 404 when a payment does not exist.
     */
    public function test_accountant_cannot_view_nonexistent_payment(): void
    {
        $this->actingAsRole('sreyneang@sbs.com');

        $this->getJson('/api/v1/payments/999999999')
            ->assertNotFound();
    }

    /**
     * Sales users cannot view a specific payment.
     */
    public function test_sales_user_cannot_view_payment_detail(): void
    {
        $paymentId = $this->createPaymentThroughCheckout();

        $this->actingAsRole('piseth@sbs.com');

        $this->getJson("/api/v1/payments/{$paymentId}")
            ->assertStatus(403)
            ->assertJsonPath(
                'message',
                'You do not have permission to perform this action.'
            );
    }

    /**
     * Users cannot view payments belonging to another business.
     */
    public function test_business_isolation_hides_foreign_payment(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Payment Business',
        ]);

        $foreignPayment = Payment::withoutGlobalScopes()->create([
            'business_id' => $otherBusiness->id,
            'payable_type' => Sale::class,
            'payable_id' => 999999,
            'user_id' => null,
            'method' => 'cash',
            'amount' => 10,
            'received' => 10,
            'change_given' => 0,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'reference' => 'FOREIGN-PAYMENT-TEST',
        ]);

        $this->actingAsRole('sokha@sbs.com');

        $this->getJson("/api/v1/payments/{$foreignPayment->id}")
            ->assertNotFound();
    }

    /**
     * Standalone payment creation and modification are unavailable.
     *
     * 405 = URL exists, but HTTP method is unsupported.
     * 404 = Requested endpoint does not exist.
     */
    public function test_standalone_payment_mutation_routes_are_unavailable(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $this->postJson('/api/v1/payments')
            ->assertStatus(405);

        $this->putJson('/api/v1/payments/1')
            ->assertStatus(405);

        $this->deleteJson('/api/v1/payments/1')
            ->assertStatus(405);

        $this->postJson('/api/v1/payments/1/approve')
            ->assertNotFound();

        $this->postJson('/api/v1/payments/1/reject')
            ->assertNotFound();
    }

    /**
     * System roles cannot be deleted and self-deletion is blocked.
     */
    public function test_system_roles_cannot_be_deleted_and_self_delete_is_blocked(): void
    {
        $admin = $this->actingAsRole('sokha@sbs.com');

        $superRole = $admin->role_id;

        $this->deleteJson("/api/v1/roles/{$superRole}")
            ->assertStatus(403);

        $this->deleteJson("/api/v1/users/{$admin->id}")
            ->assertStatus(403);
    }

    /**
     * Create a real payment through the POS checkout workflow.
     *
     * This avoids manually constructing a Sale and Payment relationship.
     */
    private function createPaymentThroughCheckout(): int
    {
        $this->actingAsRole('sokha@sbs.com');

        $product = Product::where('sku', 'SKU-1004')
            ->firstOrFail();

        $response = $this->postJson('/api/v1/pos/checkout', [
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 1,
                ],
            ],
            'payment_method' => 'cash',
        ]);

        $response->assertStatus(201);

        $saleId = $response->json('data.id');

        $sale = Sale::findOrFail($saleId);

        return (int) $sale->payments()->firstOrFail()->id;
    }
}
