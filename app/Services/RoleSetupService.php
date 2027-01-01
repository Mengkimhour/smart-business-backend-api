<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Permission;
use App\Models\Role;

/** The standard roles of a new business. Used by the demo data and by sbs:create-owner. */
class RoleSetupService
{
    /** slug => [name, description, system role, permission groups, single permissions] */
    private const ROLES = [
        'manager' => ['Manager', 'Manages products, sales, purchases and reports.', true,
            ['dashboard', 'products', 'categories', 'brands', 'customers', 'suppliers', 'sales', 'orders', 'refunds', 'purchases', 'inventory', 'reports'],
            ['expenses.view', 'expenses.create', 'branches.view']],
        'accountant' => ['Accountant', 'Finance, expenses and reports.', false,
            ['expenses', 'reports'],
            ['dashboard.view', 'branches.all', 'products.cost', 'purchases.view', 'orders.view', 'customers.view', 'suppliers.view', 'payments.view',
                'refunds.view', 'refunds.approve', 'settings.view']],
        'sales' => ['Sales / Cashier', 'POS, orders and customers.', false,
            ['customers'],
            ['dashboard.view', 'sales.view', 'sales.create', 'orders.view', 'orders.update', 'refunds.view', 'products.view', 'categories.view', 'brands.view', 'settings.view']],
        'inventory' => ['Inventory', 'Products, purchases and stock control.', false,
            ['products', 'categories', 'brands', 'suppliers', 'purchases', 'inventory'],
            ['dashboard.view', 'reports.view', 'settings.view']],
        'purchase' => ['Purchase', 'Purchasing and supplier management.', false,
            ['purchases', 'suppliers'],
            ['dashboard.view', 'products.view', 'products.cost', 'inventory.view', 'settings.view']],
        'warehouse' => ['Warehouse', 'Stock movements and receiving.', false,
            ['inventory'],
            ['dashboard.view', 'products.view', 'purchases.view', 'purchases.update', 'settings.view']],
        'customer_service' => ['Customer Service', 'Customers and order support.', false,
            ['customers'],
            ['dashboard.view', 'orders.view', 'orders.update', 'refunds.view', 'products.view', 'settings.view']],
        'auditor' => ['Auditor', 'Read-only access to financial data.', false,
            [],
            ['dashboard.view', 'branches.all', 'products.cost', 'reports.view', 'reports.export', 'orders.view', 'refunds.view', 'purchases.view',
                'expenses.view', 'inventory.view', 'settings.view']],
    ];

    /**
     * Creates the roles that do not exist yet. Roles that a business has
     * already changed keep their permissions.
     *
     * @return array<string, Role> keyed by slug
     */
    public function createFor(Business $business): array
    {
        $all = Permission::query()->where('name', 'not like', 'ai.%')->pluck('id', 'name');

        $roles = [
            'super_admin' => ['Super Admin', 'Full access to all features.', true, $all->values()],
            'admin' => ['Admin', 'Administrative access to the whole system.', true,
                $all->except(['roles.delete', 'branches.delete'])->values()],
        ];

        foreach (self::ROLES as $slug => [$name, $description, $isSystem, $groups, $extra]) {
            $roles[$slug] = [$name, $description, $isSystem, $all->filter(
                fn ($id, $permission) => in_array(explode('.', $permission)[0], $groups, true) || in_array($permission, $extra, true)
            )->values()];
        }

        $models = [];

        foreach ($roles as $slug => [$name, $description, $isSystem, $permissionIds]) {
            $role = Role::query()->firstOrCreate(
                ['business_id' => $business->id, 'slug' => $slug],
                ['name' => $name, 'description' => $description, 'is_system' => $isSystem]
            );

            if ($role->wasRecentlyCreated) {
                $role->permissions()->sync($permissionIds->all());
            }

            $models[$slug] = $role;
        }

        return $models;
    }
}
