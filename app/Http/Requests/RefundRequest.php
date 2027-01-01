<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The client sends only quantities. The amount is always calculated on the server. */
class RefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // The route checks the permission.
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.sale_item_id' => ['required', 'integer', 'distinct'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            'items.*.restock' => ['nullable', 'boolean'],
            'method' => ['required', 'in:cash,card,qr,bank_transfer'],
            'reason' => ['required', 'string', 'max:255'],
            'external_reference' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:80'],
        ];
    }
}
