<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** New permissions (branches, costs, wholesale, cancellations), discount limits and approvals at the till. */
return new class extends Migration
{
    private const GRANTS = [
        'orders.cancel' => ['super_admin', 'admin', 'manager'],
        'sales.wholesale' => ['super_admin', 'admin', 'manager'],
        'products.cost' => ['super_admin', 'admin', 'manager', 'accountant', 'inventory', 'purchase', 'auditor'],
        'branches.all' => ['super_admin', 'admin', 'accountant', 'auditor'],
    ];

    public function up(): void
    {
        foreach (self::GRANTS as $name => $roles) {
            [$group, $ability] = explode('.', $name);
            DB::table('permissions')->insertOrIgnore([
                'name' => $name, 'group' => $group, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $id = DB::table('permissions')->where('name', $name)->value('id');

            foreach (DB::table('roles')->whereIn('slug', $roles)->pluck('id') as $roleId) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
            }
        }

        // Empty: use the default for this role from config/sbs.php.
        Schema::table('roles', fn (Blueprint $t) => $t->decimal('max_discount_percent', 5, 2)->nullable());
        DB::statement('ALTER TABLE roles ADD CONSTRAINT roles_max_discount_check CHECK (max_discount_percent BETWEEN 0 AND 100)');

        Schema::create('sale_approvals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('business_id')->constrained('businesses')->noActionOnDelete();
            $t->foreignId('branch_id')->constrained('branches')->noActionOnDelete();
            $t->foreignId('requested_by')->constrained('users')->noActionOnDelete();
            $t->foreignId('approved_by')->constrained('users')->noActionOnDelete();
            $t->decimal('discount_percent', 5, 2)->default(0);
            $t->boolean('wholesale')->default(false);
            $t->string('reason', 255)->nullable();
            $t->string('token_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->foreignId('sale_id')->nullable()->constrained('sales')->noActionOnDelete();
            $t->timestamps();
            $t->index('sale_id');
            $t->index('business_id');
        });

        // A notification about one branch is only for the people of that branch.
        Schema::table('notifications', fn (Blueprint $t) => $t->foreignId('branch_id')->nullable()->index()->constrained('branches')->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::table('notifications', fn (Blueprint $t) => $t->dropConstrainedForeignId('branch_id'));
        Schema::dropIfExists('sale_approvals');
        DB::statement('ALTER TABLE roles DROP CONSTRAINT IF EXISTS roles_max_discount_check');
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn('max_discount_percent'));
        DB::table('permissions')->whereIn('name', array_keys(self::GRANTS))->delete();
    }
};
