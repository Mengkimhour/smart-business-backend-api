<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Adds the new permissions and removes the settings permission from normal staff. */
return new class extends Migration
{
    private const NEW_PERMISSIONS = [
        'refunds.view', 'refunds.create', 'refunds.approve', 'settings.financial',
    ];

    /** Permissions that were in the config but maybe not in older databases. */
    private const EXISTING_PERMISSIONS = [
        'payments.view', 'payments.approve', 'payments.reject',
        'invitations.view', 'invitations.create', 'invitations.delete',
    ];

    private const GRANTS = [
        'super_admin' => self::NEW_PERMISSIONS,
        'admin' => self::NEW_PERMISSIONS,
        'manager' => ['refunds.view', 'refunds.create', 'refunds.approve'],
        'accountant' => ['refunds.view', 'refunds.approve'],
        'sales' => ['refunds.view'],
        'customer_service' => ['refunds.view'],
        'auditor' => ['refunds.view'],
    ];

    private const STAFF = ['accountant', 'sales', 'inventory', 'purchase', 'warehouse', 'customer_service'];

    public function up(): void
    {
        foreach ([...self::NEW_PERMISSIONS, ...self::EXISTING_PERMISSIONS] as $name) {
            [$group, $ability] = explode('.', $name);
            DB::table('permissions')->insertOrIgnore([
                'name' => $name, 'group' => $group, 'ability' => $ability,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $ids = DB::table('permissions')->pluck('id', 'name');

        foreach (self::GRANTS as $slug => $names) {
            foreach (DB::table('roles')->where('slug', $slug)->pluck('id') as $roleId) {
                foreach ($names as $name) {
                    DB::table('permission_role')->insertOrIgnore(['permission_id' => $ids[$name], 'role_id' => $roleId]);
                }
            }
        }

        if (isset($ids['settings.update'])) {
            DB::table('permission_role')
                ->where('permission_id', $ids['settings.update'])
                ->whereIn('role_id', DB::table('roles')->whereIn('slug', self::STAFF)->pluck('id'))
                ->delete();
        }
    }

    public function down(): void
    {
        // settings.update is not given back to staff on purpose: that was the security problem.
        DB::table('permissions')->whereIn('name', self::NEW_PERMISSIONS)->delete();
    }
};
