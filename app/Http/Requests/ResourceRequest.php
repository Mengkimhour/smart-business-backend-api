<?php

namespace App\Http\Requests;

use App\Models\Expense;
use App\Models\Role;
use App\Models\User;
use App\Rules\ImageValue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Validation rules per CRUD resource (create/update). Mass assignment is limited to these keys. */
class ResourceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    } // permission enforced by route middleware

    /** An old expense may keep the method "qr". A new or changed expense cannot use it. */
    private static function expenseMethods(?int $id): array
    {
        $old = $id ? Expense::query()->whereKey($id)->value('payment_method') : null;

        return array_filter(array_unique(['cash', 'card', 'bank_transfer', $old]));
    }

    public static function rulesFor(string $resource, ?int $id, int $businessId, bool $isSuperAdmin = false): array
    {
        $status = ['sometimes', 'in:active,inactive'];

        return match ($resource) {
            'products' => [
                'name' => ['required', 'string', 'max:150'],
                'sku' => ['required', 'string', 'max:60', Rule::unique('products', 'sku')->where('business_id', $businessId)->ignore($id)],
                'barcode' => ['nullable', 'string', 'max:60'], 'unit' => ['nullable', 'string', 'max:20'],
                'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('business_id', $businessId)],
                'brand_id' => ['nullable', 'integer', Rule::exists('brands', 'id')->where('business_id', $businessId)],
                'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('business_id', $businessId)],
                'cost_price' => ['required', 'numeric', 'min:0'], 'selling_price' => ['required', 'numeric', 'min:0'], 'wholesale_price' => ['nullable', 'numeric', 'min:0'],
                'reorder_level' => ['nullable', 'numeric', 'min:0'], 'stock' => $id ? ['prohibited'] : ['nullable', 'numeric', 'min:0', 'max:99999999'],
                'description' => ['nullable', 'string', 'max:2000'], 'image' => ['nullable', new ImageValue], 'status' => $status,
            ],
            'categories' => ['name' => ['required', 'string', 'max:100'], 'description' => ['nullable', 'string', 'max:500'], 'status' => $status],
            'brands' => ['name' => ['required', 'string', 'max:100'], 'description' => ['nullable', 'string', 'max:500'], 'website' => ['nullable', 'url', 'max:200'], 'logo' => ['nullable', new ImageValue], 'status' => $status],
            'suppliers' => ['name' => ['required', 'string', 'max:150'], 'contact_name' => ['nullable', 'string', 'max:100'], 'email' => ['nullable', 'email'], 'phone' => ['nullable', 'string', 'max:40'], 'address' => ['nullable', 'string', 'max:500'], 'status' => $status],
            'customers' => ['name' => ['required', 'string', 'max:150'], 'email' => ['nullable', 'email'], 'phone' => ['nullable', 'string', 'max:40'], 'address' => ['nullable', 'string', 'max:500'], 'type' => ['sometimes', 'in:retail,wholesale'], 'status' => $status],
            'branches' => ['name' => ['required', 'string', 'max:100'], 'code' => ['required', 'string', 'max:30', Rule::unique('branches', 'code')->where('business_id', $businessId)->ignore($id)], 'address' => ['nullable', 'string', 'max:500'], 'phone' => ['nullable', 'string', 'max:40'], 'manager' => ['nullable', 'string', 'max:100'], 'status' => $status],
            'expenses' => ['category' => ['required', 'string', 'max:40'], 'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'], 'date' => ['required', 'date_format:Y-m-d'], 'payment_method' => ['sometimes', Rule::in(self::expenseMethods($id))], 'status' => ['sometimes', 'in:pending,approved,rejected'], 'note' => ['nullable', 'string', 'max:500'], 'currency' => ['nullable', 'in:USD,KHR'], 'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('business_id', $businessId)]],
            'users' => ['name' => ['required', 'string', 'max:100'], 'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)], 'phone' => ['nullable', 'string', 'max:40'], 'avatar' => ['nullable', new ImageValue], 'role_id' => [
                'required',
                'integer',
                Rule::exists('roles', 'id')->where('business_id', $businessId),
                function (string $attribute, mixed $value, \Closure $fail) use ($id, $isSuperAdmin, $businessId) {
                    // The form sends the role again when only the name is changed.
                    if ($isSuperAdmin || ($id && User::query()->whereKey($id)->where('role_id', $value)->exists())) {
                        return;
                    }
                    $role = Role::withoutGlobalScopes()
                        ->whereKey($value)
                        ->where('business_id', $businessId)
                        ->first();
                    if (! $role) {
                        return;
                    }
                    $normalizedSlug = str_replace('-', '_', strtolower(trim((string) $role->slug)));
                    if (in_array($normalizedSlug, ['super_admin', 'admin'], true)) {
                        $fail('This role cannot be assigned by business administrators.');
                    }
                },
            ], 'branch_id' => [
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where('business_id', $businessId),
            ], 'status' => $status, 'password' => [$id ? 'nullable' : 'required', 'string', 'min:'.config('sbs.min_password_length'), 'max:72']],
            'roles' => ['name' => [$id ? 'sometimes' : 'required', 'string', 'max:60'], 'description' => ['nullable', 'string', 'max:255'], 'permission_ids' => ['sometimes', 'array'], 'permission_ids.*' => ['integer', 'exists:permissions,id']],
            default => [],
        };
    }

    protected function prepareForValidation(): void
    {
        if (is_string($email = $this->input('email')) && $this->is('*/users*')) {
            $this->merge(['email' => mb_strtolower(trim($email))]);
        }
    }

    public function messages(): array
    {
        return ['stock.prohibited' => 'Stock cannot be changed here. Use "Adjust stock" for one branch.'];
    }

    public function rules(): array
    {
        $user = $this->user();
        $isSuperAdmin = in_array('*', $user->permissionNames(), true);

        return static::rulesFor($this->route()->parameter('resource') ?? $this->route()->defaults['resource'] ?? '', $this->route('id') ? (int) $this->route('id') : null, (int) $user->business_id, $isSuperAdmin);
    }
}
