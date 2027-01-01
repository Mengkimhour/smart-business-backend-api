<?php

namespace App\Http\Requests;

use App\Support\Limits;
use Illuminate\Foundation\Http\FormRequest;

/** Only identities and quantities are accepted from the client — prices/totals are recomputed server-side. */
class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'between:1,999999999999999999'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:100000', 'regex:/^\d{1,6}(\.\d{1,3})?$/'],
            'customer_id' => ['nullable', 'integer', 'between:1,999999999999999999'],
            'branch_id' => ['nullable', 'integer', 'between:1,999999999999999999'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'payment_method' => ['required', 'in:cash,card,bank_transfer'],
            'received' => ['nullable', 'numeric', 'min:0', 'max:'.Limits::CASH],
            'currency' => ['nullable', 'in:USD,KHR'],
            // Refunds have their own endpoint: POST orders/{id}/refunds.
            'mode' => ['nullable', 'in:quick,standard,wholesale'],
            // One key per cart. A repeated request returns the saved sale.
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:80'],
            // The total in USD that the cashier sees. The sale stops when it is different.
            'expected_total' => ['nullable', 'numeric', 'min:0', 'max:'.Limits::CASH],
            // From POST pos/approvals, when a manager allowed a discount or price above the limit of the cashier.
            'approval_token' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return ['payment_method.in' => 'This payment method is not available. Choose cash, card or bank transfer.'];
    }
}
