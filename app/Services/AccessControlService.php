<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Who may change which user and which role. */
class AccessControlService
{
    private const RANKS = ['super_admin' => 3, 'admin' => 2];

    public static function slug(?Role $role): string
    {
        return str_replace('-', '_', strtolower(trim((string) $role?->slug)));
    }

    public function isSuperAdmin(User $user): bool
    {
        return self::slug($user->role) === 'super_admin';
    }

    private function rank(?Role $role): int
    {
        return self::RANKS[self::slug($role)] ?? ($role ? 1 : 0);
    }

    /** Reason why the user cannot be changed or deleted, or null when it is allowed. */
    public function whyNotManage(User $actor, User $target): ?string
    {
        if ($actor->id === $target->id || $this->isSuperAdmin($actor)) {
            return null;
        }

        // Managers of the same level may not take over each other's accounts.
        $blocked = $this->rank($target->role) >= 2 && $this->rank($target->role) >= $this->rank($actor->role);

        return $blocked || ! $this->coversRole($actor, $target->role)
            ? 'You cannot change a user with the same or more access than you.'
            : null;
    }

    /** A business always needs one active super admin. */
    public function isLastSuperAdmin(User $user): bool
    {
        if (! $this->isSuperAdmin($user) || ! $user->isActive()) {
            return false;
        }

        return ! User::query()
            ->where('business_id', $user->business_id)
            ->where('status', 'active')
            ->whereKeyNot($user->id)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', ['super_admin', 'super-admin']))
            ->exists();
    }

    /** True when the actor has every permission of the role. */
    public function coversRole(User $actor, ?Role $role): bool
    {
        if ($role === null || $this->isSuperAdmin($actor)) {
            return true;
        }

        return self::slug($role) !== 'super_admin'
            && $role->permissions()->pluck('name')->diff($actor->permissionNames())->isEmpty();
    }

    public function assertCanAssignRole(User $actor, int $roleId): void
    {
        $role = Role::query()->where('business_id', $actor->business_id)->find($roleId);

        // Privileged roles are refused by the validation of each form.
        if ($this->rank($role) < 2 && ! $this->coversRole($actor, $role)) {
            abort(403, 'You cannot give a role that has more permissions than you have.');
        }
    }

    /**
     * The branch for a new or changed account. Staff who are limited to one branch need a branch,
     * or they could not work. Without a choice it is the branch of the person who adds them.
     * Somebody who is limited to one branch can only add people to that branch.
     */
    public function branchFor(User $actor, int $roleId, ?int $branchId): ?int
    {
        $limit = $actor->branchLimit();

        if ($limit !== null && ($branchId ?? $limit) !== $limit) {
            throw ValidationException::withMessages(['branch_id' => ['You can only choose your own branch.']]);
        }

        if ($branchId !== null || $limit !== null) {
            return $branchId ?? $limit;
        }

        $role = Role::query()->where('business_id', $actor->business_id)->find($roleId);
        $everyBranch = self::slug($role) === 'super_admin' || $role?->permissions()->where('name', 'branches.all')->exists();

        if ($everyBranch || Branch::query()->where('status', 'active')->count() <= 1) {
            return null;
        }

        return $actor->branch_id ?? throw ValidationException::withMessages([
            'branch_id' => ['Choose a branch. This role may work in one branch only.'],
        ]);
    }

    public function assertCanSetDiscount(User $actor, mixed $percent, ?Role $role = null): void
    {
        if (($percent === null && $role === null) || $this->isSuperAdmin($actor)) {
            return;
        }

        abort_unless($actor->hasPermission('roles.manage'), 403, 'You do not have permission to change the discount limit of a role.');
        abort_if($role !== null && $actor->role_id === $role->id, 403, 'You cannot change the discount limit of your own role.');
        abort_if($role !== null && $this->rank($role) >= 2, 403, 'Only a super admin can change this role.');
        abort_if((float) $percent > (float) $actor->maxDiscount(), 403, 'You cannot give a higher discount limit than your own.');
    }

    /**
     * Checks a new permission list for a role.
     *
     * @param  array<int, int>  $permissionIds
     */
    public function assertCanSetPermissions(User $actor, ?Role $role, array $permissionIds): void
    {
        $current = $role ? $role->permissions()->pluck('permissions.id')->all() : [];
        $added = array_diff($permissionIds, $current);
        $removed = array_diff($current, $permissionIds);

        if (($added === [] && $removed === []) || $this->isSuperAdmin($actor)) {
            return;
        }

        if (! $actor->hasPermission('roles.manage')) {
            abort(403, 'You do not have permission to change the permissions of a role.');
        }

        if ($role && $actor->role_id === $role->id) {
            abort(403, 'You cannot change the permissions of your own role.');
        }

        if ($role && $this->rank($role) >= 2) {
            abort(403, 'Only a super admin can change this role.');
        }

        $names = Permission::query()->whereIn('id', $added)->pluck('name');

        if ($names->diff($actor->permissionNames())->isNotEmpty()) {
            abort(403, 'You can only give permissions that you have yourself.');
        }
    }
}
