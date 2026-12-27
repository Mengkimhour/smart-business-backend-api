<?php

namespace App\Services\Bakong;

use App\Contracts\BakongGateway;
use App\Models\Business;
use App\Models\Payment;
use App\Models\Sale;
use App\Services\InventoryService;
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
            ->pluck('id');

        $expiredCount = 0;

        foreach ($paymentIds as $paymentId) {
            try {
                $paymentCandidate = Payment::withoutGlobalScopes()
                    ->whereKey($paymentId)
                    ->first();

                if (! $paymentCandidate
                    || $paymentCandidate->payable_type !== Sale::class
                    || ! is_string($paymentCandidate->qr_data)
                    || $paymentCandidate->qr_data === ''
                    || ! is_string($paymentCandidate->qr_md5)
                    || preg_match('/\A[a-fA-F0-9]{32}\z/', $paymentCandidate->qr_md5) !== 1
                    || ! hash_equals(
                        md5($paymentCandidate->qr_data),
                        strtolower($paymentCandidate->qr_md5)
                    )) {
                    continue;
                }

                $saleCandidate = Sale::withoutGlobalScopes()
                    ->where('business_id', $paymentCandidate->business_id)
                    ->whereKey($paymentCandidate->payable_id)
                    ->first();

                if (! $saleCandidate) {
                    continue;
                }

                $verification = $this->bakong->checkPayment($paymentCandidate->qr_md5);
                $verificationState = $this->verificationState($verification);

                if ($verificationState === 'uncertain') {
                    continue;
                }

                $outcome = DB::transaction(function () use (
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
                        return null;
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
                        || (int) $sale->business_id !== (int) $paymentCandidate->business_id
                        || $sale->status !== 'pending'
                        || $payment->qr_data !== $paymentCandidate->qr_data
                        || $payment->qr_md5 !== $paymentCandidate->qr_md5
                        || $payment->expired_at === null
                        || $payment->expired_at->isFuture()) {
                        return null;
                    }

                    if ($verificationState === 'paid') {
                        $business = Business::query()->find($sale->business_id);

                        if (! $business || ! $this->matchesExpectedPayment(
                            $verification,
                            $payment,
                            $sale,
                            $business
                        )) {
                            return null;
                        }

                        $transactionHash = $verification['transaction_hash'];
                        $payment->update([
                            'status' => 'paid',
                            'paid_at' => now(),
                            'reference' => $transactionHash,
                            'transaction_hash' => $transactionHash,
                        ]);
                        $sale->update([
                            'status' => 'completed',
                            'payment_status' => 'paid',
                        ]);

                        return 'paid';
                    }

                    if ($verificationState === 'not_found') {
                        return $this->expireLocked(
                            $payment,
                            $sale,
                            $payment->user_id
                        ) ? 'expired' : null;
                    }

                    return null;
                });
            } catch (Throwable $exception) {
                Log::error('Failed to expire pending Bakong payment.', [
                    'payment_id' => $paymentId,
                    'exception_class' => get_class($exception),
                    'exception_message' => $exception->getMessage(),
                ]);

                continue;
            }

            if ($outcome === 'expired') {
                $expiredCount++;
            }
        }

        return $expiredCount;
    }

    private function verificationState(array $verification): string
    {
        if (($verification['status'] ?? null) === 'paid_candidate') {
            return 'paid';
        }

        if (($verification['status'] ?? null) === 'not_found') {
            return 'not_found';
        }

        if ($this->bakong instanceof MockBakongGateway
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
