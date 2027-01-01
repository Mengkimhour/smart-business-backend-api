<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\SaleApproval;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Discounts above the limit of a role, and wholesale prices for a role without that permission.
 * A manager signs in on the spot for one sale. The approval works once, for a few minutes, and
 * only for the cashier, the branch and the values that the manager saw.
 */
class SaleApprovalService
{
    private const MINUTES = 10;

    /**
     * @param  array{email: string, password: string, branch_id: int, discount_percent?: mixed, wholesale?: bool, reason: string}  $data
     * @return array{token: string, approval: SaleApproval}
     */
    public function approve(User $cashier, array $data): array
    {
        $cashier->assertBranch((int) $data['branch_id']);

        // The same limits as the sign-in page, so this cannot be used to guess a password.
        $key = 'approval:'.$cashier->id.'|'.mb_strtolower($data['email']);
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'Too many attempts. Please try again later.');

        $manager = User::findByEmail($data['email']);

        if (! $manager || $manager->business_id !== $cashier->business_id || ! $manager->isActive()
            || ! Hash::check($data['password'], (string) $manager->password)) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['password' => ['Invalid email or password.']]);
        }

        RateLimiter::clear($key);
        $discount = number_format((float) ($data['discount_percent'] ?? 0), 2, '.', '');
        $wholesale = (bool) ($data['wholesale'] ?? false);

        abort_if($manager->id === $cashier->id, 403, 'Another person must approve this sale.');
        $manager->assertBranch((int) $data['branch_id']);
        abort_if(bccomp($discount, $manager->maxDiscount(), 2) > 0, 403, 'This manager may not approve such a high discount.');
        abort_if($wholesale && ! $manager->hasPermission('sales.wholesale'), 403, 'This manager may not approve wholesale prices.');

        $token = Str::random(48);
        $approval = SaleApproval::create([
            'business_id' => $cashier->business_id, 'branch_id' => (int) $data['branch_id'],
            'requested_by' => $cashier->id, 'approved_by' => $manager->id,
            'discount_percent' => $discount, 'wholesale' => $wholesale, 'reason' => $data['reason'],
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(self::MINUTES),
        ]);
        ActivityLogger::record('sale.approval_given', $approval, [
            'approved_by' => $manager->id, 'discount_percent' => $discount, 'wholesale' => $wholesale, 'reason' => $data['reason'],
        ]);

        return ['token' => $token, 'approval' => $approval->setRelation('approver', $manager)];
    }

    /**
     * Checks the discount and the wholesale mode of a checkout. Call it inside the transaction of
     * the sale. Returns the approval to attach to the sale, or null when the cashier needs none.
     */
    public function check(User $cashier, int $branchId, string $discount, bool $wholesale, ?string $token): ?SaleApproval
    {
        $limit = $cashier->maxDiscount();
        $tooHigh = bccomp($discount, $limit, 2) > 0;
        $notAllowed = $wholesale && ! $cashier->hasPermission('sales.wholesale');

        if (! $tooHigh && ! $notAllowed) {
            return null;
        }

        $approval = $token ? SaleApproval::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first() : null;

        $valid = $approval && ! $approval->used_at && $approval->expires_at->isFuture()
            && $approval->requested_by === $cashier->id && $approval->branch_id === $branchId
            && (! $tooHigh || bccomp($discount, (string) $approval->discount_percent, 2) <= 0)
            && (! $notAllowed || $approval->wholesale);

        if ($valid) {
            return $approval;
        }

        throw ValidationException::withMessages(array_filter([
            'approval_token' => [$token ? 'This approval is not valid any more. Ask a manager again.' : 'A manager must approve this sale.'],
            'discount_percent' => $tooHigh ? ['You may give a discount of up to '.rtrim(rtrim($limit, '0'), '.').'%.'] : null,
            'mode' => $notAllowed ? ['You may not sell with wholesale prices.'] : null,
        ]));
    }

    public function attach(SaleApproval $approval, Sale $sale): void
    {
        $approval->update(['used_at' => now(), 'sale_id' => $sale->id]);
    }
}
