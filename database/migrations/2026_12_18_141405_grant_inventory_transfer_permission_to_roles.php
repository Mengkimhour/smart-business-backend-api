<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'name' => 'inventory.transfer',
            'group' => 'inventory',
            'ability' => 'transfer',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionId = DB::table('permissions')
            ->where('name', 'inventory.transfer')
            ->value('id');

        $roleIds = DB::table('roles')
            ->whereIn('slug', [
                'super_admin',
                'admin',
                'manager',
                'inventory',
                'warehouse',
            ])
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('permission_role')->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
            ]);
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')
            ->where('name', 'inventory.transfer')
            ->value('id');

        if (! $permissionId) {
            return;
        }

        $roleIds = DB::table('roles')
            ->whereIn('slug', [
                'super_admin',
                'admin',
                'manager',
                'inventory',
                'warehouse',
            ])
            ->pluck('id');

        DB::table('permission_role')
            ->where('permission_id', $permissionId)
            ->whereIn('role_id', $roleIds)
            ->delete();

        // Remove the permission created by this migration.
        DB::table('permissions')
            ->where('id', $permissionId)
            ->delete();
    }
};
