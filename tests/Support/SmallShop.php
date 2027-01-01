<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\RoleSetupService;
use Laravel\Sanctum\Sanctum;

/** An empty shop with round numbers, so every expected result can be calculated by hand. */
trait SmallShop
{
    protected Business $shop;

    protected Branch $branchA;

    protected Branch $branchB;

    protected Product $apple;   // cost 1.00, price 2.00, wholesale 1.50, 100 pieces in branch A

    protected Product $bread;   // cost 0.50, price 1.25, no wholesale price, 100 pieces in branch A

    /** @var array<string, User> */
    protected array $staff = [];

    protected function openShop(float $taxRate = 10, float $rate = 4000): void
    {
        $this->shop = Business::create([
            'name' => 'Small Shop', 'currency' => 'USD', 'exchange_rate' => $rate, 'tax_rate' => $taxRate,
            'low_stock_threshold' => 7,
        ])->fresh();
        $this->branchA = $this->branch('Branch A', 'A');
        $this->branchB = $this->branch('Branch B', 'B');

        foreach (app(RoleSetupService::class)->createFor($this->shop) as $slug => $role) {
            $this->staff[$slug] = User::create([
                'business_id' => $this->shop->id, 'branch_id' => $this->branchA->id, 'role_id' => $role->id,
                'name' => ucfirst($slug), 'email' => "{$slug}@small.shop", 'password' => 'secret-password', 'status' => 'active',
            ]);
        }

        $this->apple = $this->product('Apple', 'APPLE', 1.00, 2.00, 1.50);
        $this->bread = $this->product('Bread', 'BREAD', 0.50, 1.25, null);
    }

    protected function branch(string $name, string $code): Branch
    {
        return Branch::create(['business_id' => $this->shop->id, 'name' => $name, 'code' => $code, 'status' => 'active']);
    }

    protected function product(string $name, string $sku, float $cost, float $price, ?float $wholesale, float $stock = 100): Product
    {
        $product = Product::create([
            'business_id' => $this->shop->id, 'name' => $name, 'sku' => $sku, 'barcode' => "BC-{$sku}",
            'cost_price' => $cost, 'selling_price' => $price, 'wholesale_price' => $wholesale, 'reorder_level' => 5, 'status' => 'active',
        ]);
        Inventory::create(['business_id' => $this->shop->id, 'branch_id' => $this->branchA->id, 'product_id' => $product->id, 'quantity' => $stock]);

        return $product;
    }

    protected function customer(string $name = 'Customer'): Customer
    {
        return Customer::create(['business_id' => $this->shop->id, 'name' => $name]);
    }

    protected function as(string $role): User
    {
        // A fresh user, like in a new request.
        $user = User::findOrFail($this->staff[$role]->id);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    /** @param array<string, float> $items SKU => quantity */
    protected function checkout(array $items, array $extra = [])
    {
        return $this->postJson('/api/v1/pos/checkout', $extra + [
            'items' => array_map(fn ($sku, $qty) => ['product_id' => Product::where('sku', $sku)->value('id'), 'qty' => $qty], array_keys($items), $items),
            'branch_id' => $this->branchA->id,
            'payment_method' => 'cash',
        ]);
    }

    protected function sell(array $items, array $extra = []): Sale
    {
        return Sale::findOrFail($this->checkout($items, $extra)->assertCreated()->json('data.id'));
    }

    /**
     * An order as the old version saved it when the customer paid with Bakong
     * KHQR. The application cannot create such an order any more.
     * $status is the status of the payment.
     */
    protected function oldQrSale(array $items, string $status = 'pending', array $extra = []): Sale
    {
        $sale = $this->sell($items, $extra);
        $paid = $status === 'paid';
        $sale->update($paid ? [] : ['status' => 'pending', 'payment_status' => 'unpaid', 'paid_at' => null, 'completed_at' => null, 'recognized_at' => null]);
        $code = 'OLD-QR-'.$sale->number;
        $sale->payments()->sole()->forceFill([
            'method' => 'qr', 'status' => $status, 'received' => null, 'change_given' => 0,
            'paid_at' => $paid ? now() : null, 'qr_data' => $code, 'qr_md5' => md5($code), 'qr_reference' => "REF-{$sale->number}",
            'transaction_hash' => $paid ? hash('sha256', $code) : null, 'expired_at' => now()->addMinutes(5),
        ])->save();

        return $sale->fresh();
    }

    /** An order without a payment, as an older version could save it. The stock is already taken. */
    protected function unpaidSale(array $items, string $status = 'pending'): Sale
    {
        $subtotal = collect($items)->map(fn ($qty, $sku) => $qty * (float) Product::where('sku', $sku)->value('selling_price'))->sum();
        $tax = round($subtotal * (float) $this->shop->tax_rate / 100, 2);
        $sale = Sale::create([
            'business_id' => $this->shop->id, 'branch_id' => $this->branchA->id, 'user_id' => $this->staff['sales']->id,
            'number' => 'OLD-'.(Sale::withoutGlobalScopes()->max('id') + 1), 'subtotal' => $subtotal, 'tax' => $tax, 'tax_rate' => $this->shop->tax_rate,
            'total' => $subtotal + $tax, 'total_in_currency' => $subtotal + $tax, 'status' => $status, 'payment_status' => 'unpaid',
        ]);

        foreach ($items as $sku => $qty) {
            $product = Product::where('sku', $sku)->firstOrFail();
            $sale->items()->create([
                'product_id' => $product->id, 'name' => $product->name, 'sku' => $sku, 'quantity' => $qty, 'unit_price' => $product->selling_price,
                'unit_cost' => $product->cost_price, 'line_total' => $qty * (float) $product->selling_price,
            ]);
            app(InventoryService::class)->move($product, $this->branchA->id, "-{$qty}", 'out', 'Sale', $sale->number, null, $sale);
        }

        return $sale->fresh();
    }

    protected function stock(Product $product, ?Branch $branch = null): float
    {
        return (float) Inventory::withoutGlobalScopes()->where('product_id', $product->id)
            ->when($branch, fn ($q) => $q->where('branch_id', $branch->id))->sum('quantity');
    }
}
