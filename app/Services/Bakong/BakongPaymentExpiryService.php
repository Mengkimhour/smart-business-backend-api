<?php

namespace App\Services\Bakong;

use App\Contracts\BakongGateway;
use App\Models\Business;
use App\Models\Payment;
use App\Models\Sale;
use App\Services\InventoryService;
use App\Services\NotificationService;
use App\Services\ReportCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class BakongPaymentExpiryService
{
    public function __construct(
        private InventoryService $inventory,
        private BakongGateway $bakong
    ) {}

    /** Scheduled every minute: close or complete QR payments whose time is over. */
    public function expirePending(): int
    {
        $paymentIds = Payment::withoutGlobalScopes()
            ->where('method', 'qr')
            ->where('status', 'pending')
            ->where('payable_type', Sale::class)
            ->whereNotNull('qr_data')
            ->whereNotNull('qr_md5')
            ->whereNotNull('expired_at')
            ->where('expired_at', '<=', now())
            ->orderBy('id')
            ->pluck('id');

        $expiredCount = 0;

        foreach ($paymentIds as $paymentId) {
            if ($this->reconcile($paymentId) === 'expired') {
                $expiredCount++;
            }
        }

        return $expiredCount;
    }

    /**
     * Ask the bank about one pending QR payment and save the answer.
     *
     * paid         the bank confirmed the exact amount, currency and account
     * pending      not paid yet, the QR code is still valid
     * expired      not paid in time: the order is cancelled and stock is returned
     * needs_review no clear answer after the time limit: a manager must decide
     * uncertain    no clear answer yet: try again later
     * skipped      nothing to do (already handled, or changed by another request)
     */
    public function reconcile(int $paymentId): string
    {
        $candidate = Payment::withoutGlobalScopes()->whereKey($paymentId)->first();

        if (! $candidate
            || $candidate->status !== 'pending'
            || $candidate->method !== 'qr'
            || $candidate->payable_type !== Sale::class) {
            return 'skipped';
        }

        try {
            $outcome = $this->askBankAndSave($candidate);
        } catch (Throwable $exception) {
            Log::error('Failed to expire pending Bakong payment.', [
                'payment_id' => $paymentId,
                'exception_class' => get_class($exception),
                'exception_message' => $exception->getMessage(),
            ]);

            $outcome = 'uncertain';
        }

        if ($outcome === 'uncertain' && $this->reviewIsDue($candidate)) {
            $outcome = $this->moveToReview($candidate);
        }

        if (in_array($outcome, ['paid', 'expired', 'needs_review'], true)) {
            ReportCache::forget((int) $candidate->business_id);
        }

        return $outcome;
    }

    private function askBankAndSave(Payment $paymentCandidate): string
    {
        if (! is_string($paymentCandidate->qr_data)
            || $paymentCandidate->qr_data === ''
            || ! is_string($paymentCandidate->qr_md5)
            || preg_match('/\A[a-fA-F0-9]{32}\z/', $paymentCandidate->qr_md5) !== 1
            || ! hash_equals(
                md5($paymentCandidate->qr_data),
                strtolower($paymentCandidate->qr_md5)
            )) {
            return 'uncertain';
        }

        $saleExists = Sale::withoutGlobalScopes()
            ->where('business_id', $paymentCandidate->business_id)
            ->whereKey($paymentCandidate->payable_id)
            ->exists();

        if (! $saleExists) {
            return 'uncertain';
        }

        // The bank is asked outside the transaction, so no row stays locked
        // while waiting for the network.
        $verification = $this->bakong->checkPayment($paymentCandidate->qr_md5);
        $verificationState = $this->verificationState($verification, $paymentCandidate);

        if ($verificationState === 'uncertain') {
            return 'uncertain';
        }

        return DB::transaction(function () use (
            $paymentCandidate,
            $verification,
            $verificationState
        ) {
            $sale = Sale::withoutGlobalScopes()
                ->where('business_id', $paymentCandidate->business_id)
                ->whereKey($paymentCandidate->payable_id)
                ->lockForUpdate()
                ->first();

            if (! $sale) {
                return 'uncertain';
            }

            $payment = Payment::withoutGlobalScopes()
                ->whereKey($paymentCandidate->id)
                ->lockForUpdate()
                ->first();

            if (! $payment
                || $payment->status !== 'pending'
                || $payment->method !== 'qr'
                || $payment->payable_type !== Sale::class
                || (int) $payment->payable_id !== (int) $sale->id
                || (int) $payment->business_id !== (int) $sale->business_id
                || $sale->status !== 'pending'
                || $payment->qr_data !== $paymentCandidate->qr_data
                || $payment->qr_md5 !== $paymentCandidate->qr_md5) {
                return 'skipped';
            }

            if ($verificationState === 'paid') {
                $business = Business::query()->find($sale->business_id);

                if (! $business || ! $this->matchesExpectedPayment(
                    $verification,
                    $payment,
                    $sale,
                    $business
                )) {
                    return 'uncertain';
                }

                $transactionHash = $verification['transaction_hash'];
                $payment->update([
                    'status' => 'paid',
                    'paid_at' => now(),
                    'reference' => $transactionHash,
                    'transaction_hash' => $transactionHash,
                    'last_checked_at' => now(),
                ]);
                $sale->update([
                    'status' => 'completed',
                    'payment_status' => 'paid',
                ]);

                return 'paid';
            }

            // Not paid. The order stays open while the QR code is still valid.
            if ($payment->expired_at === null || $payment->expired_at->isFuture()) {
                $payment->update(['last_checked_at' => now()]);

                return 'pending';
            }

            return $this->expireLocked($payment, $sale, $payment->user_id) ? 'expired' : 'skipped';
        });
    }

    private function reviewIsDue(Payment $payment): bool
    {
        return $payment->expired_at !== null
            && $payment->expired_at->copy()
                ->addMinutes((int) config('services.bakong.review_after_minutes', 30))
                ->isPast();
    }

    /** The stock stays reserved until a manager approves or rejects the payment. */
    private function moveToReview(Payment $payment): string
    {
        $reason = 'The bank gave no clear answer about this payment. Check the bank account, then approve or reject it.';

        $updated = Payment::withoutGlobalScopes()
            ->whereKey($payment->id)
            ->where('status', 'pending')
            ->update(['status' => 'needs_review', 'review_notes' => $reason, 'updated_at' => now()]);

        $sale = $updated
            ? Sale::withoutGlobalScopes()->whereKey($payment->payable_id)->first()
            : null;

        if ($sale) {
            app(NotificationService::class)->paymentNeedsReview($sale, $reason);
        }

        return $updated ? 'needs_review' : 'skipped';
    }

    /**
     * One last check, some minutes after a QR order was cancelled or expired.
     * A customer can pay in the last second, when the order is already closed.
     */
    public function recheckClosed(): int
    {
        $payments = Payment::withoutGlobalScopes()
            ->where('method', 'qr')
            ->whereIn('status', ['expired', 'cancelled'])
            ->where('payable_type', Sale::class)
            ->whereNull('final_checked_at')
            ->whereNotNull('qr_md5')
            ->whereBetween('expired_at', [now()->subDays(2), now()->subMinutes(10)])
            ->orderBy('expired_at')
            ->limit(20)
            ->get();

        $found = 0;

        foreach ($payments as $payment) {
            try {
                $state = $this->verificationState($this->bakong->checkPayment($payment->qr_md5), $payment);
            } catch (Throwable) {
                continue; // Try again in the next run.
            }

            if ($state === 'uncertain') {
                continue;
            }

            if ($state === 'not_found') {
                $payment->update(['final_checked_at' => now()]);

                continue;
            }

            $reason = 'The customer paid after the order was closed. Return the money, then reject this payment.';
            $payment->update(['status' => 'needs_review', 'review_notes' => $reason, 'final_checked_at' => now()]);
            $sale = Sale::withoutGlobalScopes()->whereKey($payment->payable_id)->first();

            if ($sale) {
                app(NotificationService::class)->paymentNeedsReview($sale, $reason);
            }

            $found++;
        }

        return $found;
    }

    private function verificationState(array $verification, Payment $payment): string
    {
        if (($verification['status'] ?? null) === 'paid_candidate') {
            return 'paid';
        }

        if (($verification['status'] ?? null) === 'not_found') {
            return 'not_found';
        }

        // The mock gateway may only decide about QR codes that it created itself.
        if ($this->bakong instanceof MockBakongGateway
            && str_starts_with((string) $payment->qr_data, 'MOCK-KHQR:')
            && ($verification['status'] ?? null) === 'pending') {
            return 'not_found';
        }

        return 'uncertain';
    }

    private function matchesExpectedPayment(
        array $verification,
        Payment $payment,
        Sale $sale,
        Business $business
    ): bool {
        $currency = $payment->currency;
        $decimals = match ($currency) {
            'KHR' => 0,
            'USD' => 2,
            default => null,
        };
        $amount = $verification['amount'] ?? null;

        if ($decimals === null
            || (! is_string($amount) && ! is_int($amount) && ! is_float($amount))) {
            return false;
        }

        $amountString = (string) $amount;
        $fraction = explode('.', $amountString, 2)[1] ?? '';

        return ($verification['response_code'] ?? null) === 0
            && is_string($verification['transaction_hash'] ?? null)
            && trim($verification['transaction_hash']) !== ''
            && is_string($business->bakong_account_id)
            && $business->bakong_account_id !== ''
            && ($verification['to_account_id'] ?? null) === $business->bakong_account_id
            && $currency === $sale->currency
            && ($verification['currency'] ?? null) === $currency
            && preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $amountString) === 1
            && strlen(rtrim($fraction, '0')) <= $decimals
            && bccomp(
                $amountString,
                (string) $sale->total_in_currency,
                $decimals
            ) === 0;
    }

    public function expireLocked(
        Payment $payment,
        Sale $sale,
        ?int $userId
    ): bool {
        if (
            $payment->method !== 'qr'
            || $payment->status !== 'pending'
            || $payment->payable_type !== Sale::class
            || (int) $payment->payable_id !== (int) $sale->id
            || (int) $payment->business_id !== (int) $sale->business_id
            || $payment->expired_at === null
            || $payment->expired_at->isFuture()
            || $sale->status !== 'pending'
        ) {
            return false;
        }

        $items = $sale->items()
            ->with('product')
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            if (! $item->product) {
                throw new RuntimeException(
                    "Cannot expire payment {$payment->id}: sale item {$item->id} has no product to restore."
                );
            }

            $this->inventory->move(
                $item->product,
                $sale->branch_id,
                (string) $item->quantity,
                'in',
                'Expired QR payment',
                $sale->number,
                $userId,
                $sale
            );
        }

        $payment->update([
            'status' => 'expired',
        ]);

        $sale->update([
            'status' => 'cancelled',
        ]);

        return true;
    }
}
