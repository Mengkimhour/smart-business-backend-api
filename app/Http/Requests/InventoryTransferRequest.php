<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InventoryTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authorization is enforced by permission middleware.
        return true;
    }

    public function rules(): array
    {
        $businessId = (int) $this->user()->business_id;

        return [
            'from_branch_id' => [
                'required',
                'integer',
                'min:1',
                'different:to_branch_id',
                Rule::exists('branches', 'id')
                    ->where('business_id', $businessId)
                    ->where('status', 'active'),
            ],

            'to_branch_id' => [
                'required',
                'integer',
                'min:1',
                'different:from_branch_id',
                Rule::exists('branches', 'id')
                    ->where('business_id', $businessId)
                    ->where('status', 'active'),
            ],

            'note' => [
                'nullable',
                'string',
                'max:1000',
            ],

            'items' => [
                'required',
                'array',
                'min:1',
                'max:100',
            ],

            'items.*.product_id' => [
                'required',
                'integer',
                'min:1',
                'distinct',
                Rule::exists('products', 'id')
                    ->where('business_id', $businessId)
                    ->where('status', 'active'),
            ],

            'items.*.quantity' => [
                'required',
                'numeric',
                'gt:0',
                'regex:/^\d{1,12}(\.\d{1,3})?$/',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'from_branch_id.different' =>
                'Source and destination branches must be different.',

            'to_branch_id.different' =>
                'Source and destination branches must be different.',

            'items.min' =>
                'At least one product is required.',

            'items.*.product_id.distinct' =>
                'A product can only appear once in a transfer.',

            'items.*.quantity.regex' =>
                'Quantity must be positive and have no more than 3 decimal places.',
        ];
    }
}
