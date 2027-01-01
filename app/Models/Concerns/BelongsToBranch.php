<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Branch isolation, on top of the business isolation: a user who is limited to one branch can only
 * read and change records of that branch. A record of another branch looks like it does not exist.
 */
trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope('branch', function (Builder $builder) {
            $user = auth('sanctum')->user() ?? auth()->user();

            if ($user instanceof User && ($branch = $user->branchLimit()) !== null) {
                $builder->getModel()->limitToBranch($builder, $branch);
            }
        });
    }

    public function limitToBranch(Builder $query, int $branchId): void
    {
        $query->where($this->getTable().'.branch_id', $branchId);
    }
}
