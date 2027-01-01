<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Payment;
use App\Models\Sale;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentBusinessScopingTest extends TestCase
{
    public function test_user_can_list_own_business_payments(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');

        $payment = Payment::query()
            ->where('business_id', $user->business_id)
            ->latest('id')
            ->firstOrFail();

        $response = $this->getJson('/api/v1/payments');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($payment->id, $ids);
    }

    public function test_foreign_business_payments_are_excluded_from_index(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');

        $foreignBusiness = Business::create([
            'name' => 'Foreign Biz',
            'currency' => 'USD',
        ]);

        $foreignBranch = Branch::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Foreign Branch',
            'code' => 'FB-01',
            'status' => 'active',
        ]);

        $foreignSale = Sale::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'branch_id' => $foreignBranch->id,
            'number' => 'ORD-FB-01',
            'mode' => 'standard',
            'subtotal' => 1.00,
            'discount' => 0,
            'discount_percent' => 0,
            'tax' => 0,
            'tax_rate' => 0,
            'total' => 1.00,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'total_in_currency' => 1.00,
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);

        $foreignPayment = Payment::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'payable_type' => Sale::class,
            'payable_id' => $foreignSale->id,
            'method' => 'cash',
            'amount' => 1.00,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $response = $this->getJson('/api/v1/payments');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertNotContains($foreignPayment->id, $ids);
    }

    public function test_user_can_view_own_business_payment(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');

        $payment = Payment::query()
            ->where('business_id', $user->business_id)
            ->firstOrFail();

        $this->getJson("/api/v1/payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $payment->id);
    }

    public function test_foreign_payment_show_returns_404(): void
    {
        $this->actingAsRole('sokha@sbs.com');

        $foreignBusiness = Business::create([
            'name' => 'Foreign Biz 2',
            'currency' => 'USD',
        ]);

        $foreignBranch = Branch::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Foreign Branch 2',
            'code' => 'FB-02',
            'status' => 'active',
        ]);

        $foreignSale = Sale::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'branch_id' => $foreignBranch->id,
            'number' => 'ORD-FB-02',
            'mode' => 'standard',
            'subtotal' => 1.00,
            'discount' => 0,
            'discount_percent' => 0,
            'tax' => 0,
            'tax_rate' => 0,
            'total' => 1.00,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'total_in_currency' => 1.00,
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);

        $foreignPayment = Payment::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'payable_type' => Sale::class,
            'payable_id' => $foreignSale->id,
            'method' => 'cash',
            'amount' => 1.00,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $this->getJson("/api/v1/payments/{$foreignPayment->id}")
            ->assertNotFound();
    }

    public function test_user_with_null_business_cannot_access_foreign_payment(): void
    {
        $user = $this->actingAsRole('sokha@sbs.com');
        $user->business_id = null;
        $user->save();

        Sanctum::actingAs($user, ['*']);

        $foreignBusiness = Business::create([
            'name' => 'Foreign Biz 3',
            'currency' => 'USD',
        ]);

        $foreignBranch = Branch::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Foreign Branch 3',
            'code' => 'FB-03',
            'status' => 'active',
        ]);

        $foreignSale = Sale::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'branch_id' => $foreignBranch->id,
            'number' => 'ORD-FB-03',
            'mode' => 'standard',
            'subtotal' => 1.00,
            'discount' => 0,
            'discount_percent' => 0,
            'tax' => 0,
            'tax_rate' => 0,
            'total' => 1.00,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'total_in_currency' => 1.00,
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);

        $foreignPayment = Payment::withoutGlobalScopes()->create([
            'business_id' => $foreignBusiness->id,
            'payable_type' => Sale::class,
            'payable_id' => $foreignSale->id,
            'method' => 'cash',
            'amount' => 1.00,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        $this->getJson("/api/v1/payments/{$foreignPayment->id}")
            ->assertNotFound();
    }
}
