<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\User;

/** One rule: "amount" in a request is in "currency". The server converts it to USD. */
class ExpenseService
{
    public function __construct(private CurrencyService $currency, private DocumentNumberService $numbers) {}

    public function forCreate(array $data, User $user): array
    {
        $canApprove = $user->hasPermission('expenses.approve');

        if (! $canApprove && ($data['status'] ?? 'pending') !== 'pending') {
            abort(403, 'You do not have permission to approve or reject expenses.');
        }

        $currency = $this->currency->normalize($data['currency'] ?? null);

        return $this->withAmounts($data, $currency, $this->currency->currentRate($user->business)) + [
            'business_id' => $user->business_id,
            'branch_id' => array_key_exists('branch_id', $data) ? $data['branch_id'] : $user->branch_id,
            'reference' => $this->numbers->next($user->business_id, 'expense'),
            'user_id' => $user->id,
            'status' => $canApprove ? 'approved' : 'pending',
        ];
    }

    public function forUpdate(array $data, Expense $expense, User $user): array
    {
        $newStatus = $data['status'] ?? $expense->status;

        if (! $user->hasPermission('expenses.approve') && ($expense->status !== 'pending' || $newStatus !== 'pending')) {
            abort(403, $expense->status !== 'pending'
                ? 'This expense is already approved or rejected. Ask a user who can approve expenses.'
                : 'You do not have permission to approve or reject expenses.');
        }

        $currency = $this->currency->normalize($data['currency'] ?? $expense->currency);

        // The rate of the day when the expense was saved stays, so old reports do not change.
        $rate = $currency === $expense->currency
            ? (string) $expense->exchange_rate
            : $this->currency->currentRate($user->business);

        return $this->withAmounts($data, $currency, $rate);
    }

    private function withAmounts(array $data, string $currency, string $rate): array
    {
        $typed = $this->currency->round((string) $data['amount'], $this->currency->decimals($currency));
        $usd = $this->currency->toBase($typed, $currency, $rate);

        if (bccomp($usd, '0.01', 2) < 0) {
            abort(422, 'The amount is too small.');
        }

        return ['amount' => $usd, 'amount_in_currency' => $typed, 'currency' => $currency, 'exchange_rate' => $rate] + $data;
    }
}
