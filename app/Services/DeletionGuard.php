<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Decides if a record can be deleted without losing history. */
class DeletionGuard
{
    public function __construct(private AccessControlService $access) {}

    /** @return array{0: int, 1: string}|null HTTP status and reason, or null when the delete is allowed */
    public function check(Model $model, User $actor): ?array
    {
        return match (true) {
            $model instanceof Branch => $this->branch($model),
            $model instanceof Product => $this->product($model),
            $model instanceof Role => $this->role($model),
            $model instanceof User => $this->user($model, $actor),
            $model instanceof Expense => $model->status !== 'pending' && ! $actor->hasPermission('expenses.approve')
                ? [403, 'Only a user who can approve expenses can delete this expense.'] : null,
            default => null,
        };
    }

    private function branch(Branch $branch): ?array
    {
        $used = $this->used($branch->id, [
            'sales' => ['sales', ['branch_id']],
            'purchases' => ['purchases', ['branch_id']],
            'stock' => ['inventory', ['branch_id']],
            'stock movements' => ['inventory_movements', ['branch_id']],
            'transfers' => ['inventory_transfers', ['from_branch_id', 'to_branch_id']],
            'expenses' => ['expenses', ['branch_id']],
            'users' => ['users', ['branch_id']],
        ]);

        return $used ? [409, "This branch has {$used}. Set it to inactive instead, so its history stays."] : null;
    }

    private function product(Product $product): ?array
    {
        // A product that was created by mistake has only its opening stock. That is not history.
        if (DB::table('inventory_movements')->where('product_id', $product->id)
            ->where(fn ($q) => $q->where('reason', '<>', 'Opening stock')->orWhereNull('reason'))->exists()) {
            return [409, 'This product has stock movements. Archive it instead, so its history stays.'];
        }

        $used = $this->used($product->id, [
            'sales' => ['sale_items', ['product_id']],
            'purchases' => ['purchase_items', ['product_id']],
            'transfers' => ['inventory_transfer_items', ['product_id']],
        ]);

        return $used ? [409, "This product has {$used}. Archive it instead, so its history stays."] : null;
    }

    private function role(Role $role): ?array
    {
        if ($role->is_system || $role->business_id === null) {
            return [403, 'System roles cannot be deleted.'];
        }

        if ($role->users()->exists()) {
            return [409, 'Some users have this role. Give them another role first.'];
        }

        $invited = DB::table('user_invitations')->where('role_id', $role->id)
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->exists();

        return $invited ? [409, 'An open invitation uses this role. Revoke it first.'] : null;
    }

    private function user(User $user, User $actor): ?array
    {
        if ($user->id === $actor->id) {
            return [403, 'You cannot delete your own account.'];
        }

        if ($reason = $this->access->whyNotManage($actor, $user)) {
            return [403, $reason];
        }

        return $this->access->isLastSuperAdmin($user)
            ? [403, 'The last super admin cannot be deleted.'] : null;
    }

    /** @param array<string, array{0: string, 1: array<int, string>}> $places */
    private function used(int $id, array $places): string
    {
        $found = [];

        foreach ($places as $label => [$table, $columns]) {
            $exists = DB::table($table)->where(function ($q) use ($columns, $id) {
                foreach ($columns as $column) {
                    $q->orWhere($column, $id);
                }
            })->exists();

            if ($exists) {
                $found[] = $label;
            }
        }

        return implode(', ', $found);
    }
}
