<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Create the permission if it does not already exist.
        DB::table('permissions')->insertOrIgnore([
            'name' => 'bakong.update',
            'group' => 'bakong',
            'ability' => 'update',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionId = DB::table('permissions')
            ->where('name', 'bakong.update')
            ->value('id');

        if (! $permissionId) {
            throw new RuntimeException(
                'Unable to create or find the bakong.update permission.'
            );
        }

        // Grant permission only to system super_admin and admin roles.
        $roleIds = DB::table('roles')
            ->where('is_system', true)
            ->whereIn('slug', ['super_admin', 'admin'])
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
        // Intentionally retain permission records and role assignments.
        // They may have existed before this migration.
    }
};
