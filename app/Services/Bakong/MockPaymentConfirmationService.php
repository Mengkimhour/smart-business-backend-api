<?php

namespace App\Services\Bakong;

use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class MockPaymentConfirmationService
{
    public function __construct(
        private MockBakongGateway $bakong,
        private BakongPaymentExpiryService $expiry
    ) {}

    /**
     * Confirm a mock QR payment.
     * Development and testing only.
     */
    public function confirm(int $paymentId, User $user): array
    {
        return DB::transaction(function () use ($paymentId, $user) {
            $paymentCandidate = Payment::query()
                ->where('business_id', $user->business_id)
                ->whereKey($paymentId)
                ->firstOrFail();

            if ($paymentCandidate->payable_type !== Sale::class) {
                throw new UnprocessableEntityHttpException(
                    'Only QR sale payments can be confirmed.'
                );
            }

            $sale = Sale::query()
                ->where('business_id', $user->business_id)
                ->whereKey($paymentCandidate->payable_id)
                ->lockForUpdate()
                ->firstOrFail();

            $payment = Payment::query()
                ->where('business_id', $user->business_id)
                ->whereKey($paymentId)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                (int) $payment->business_id !== (int) $user->business_id
                || (int) $sale->business_id !== (int) $user->business_id
            ) {
                abort(404);
            }

            if (
                $payment->method !== 'qr'
                || !$payment->qr_data
                || $payment->payable_type !== Sale::class
                || (int) $payment->payable_id !== (int) $sale->id
            ) {
                throw new UnprocessableEntityHttpException(
                    'Only QR sale payments can be confirmed.'
                );
            }

            if ($payment->status === 'paid') {
                return [
                    'payment' => $payment,
                    'sale' => $sale,
                    'already_confirmed' => true,
                    'expired' => false,
                ];
            }

            if ($payment->status !== 'pending') {
                throw new UnprocessableEntityHttpException(
                    'Payment is not pending.'
                );
            }

            if ($sale->status !== 'pending') {
                throw new UnprocessableEntityHttpException(
                    'Sale is not pending.'
                );
            }

            if (
                $payment->expired_at !== null
                && $payment->expired_at->isPast()
            ) {
                $this->expiry->expireLocked(
                    $payment,
                    $sale,
                    $user->id
                );

                return [
                    'payment' => $payment->fresh(),
                    'sale' => $sale->fresh(),
                    'already_confirmed' => false,
                    'expired' => true,
                ];
            }

            $result = $this->bakong->simulateSuccessfulPayment(
                $payment->qr_data,
                $payment->qr_reference,
                (string) $sale->total_in_currency,
                $sale->currency
            );

            $decimals = $sale->currency === 'KHR' ? 0 : 2;

            if (
                ($result['status'] ?? null) !== 'paid'
                || ($result['currency'] ?? null) !== $sale->currency
                || !isset($result['amount'])
                || !is_numeric($result['amount'])
                || bccomp(
                    (string) $result['amount'],
                    (string) $sale->total_in_currency,
                    $decimals
                ) !== 0
            ) {
                throw new UnprocessableEntityHttpException(
                    'Mock payment amount or currency did not match the sale.'
                );
            }

            $payment->update([
                'status' => 'paid',
                'paid_at' => $result['paid_at'],
                'reference' => $result['transaction_hash'],
                'transaction_hash' => $result['transaction_hash'],
            ]);

            $sale->update([
                'status' => 'completed',
                'payment_status' => 'paid',
            ]);

            return [
                'payment' => $payment->fresh(),
                'sale' => $sale->fresh(),
                'already_confirmed' => false,
                'expired' => false,
            ];
        });
    }
}
