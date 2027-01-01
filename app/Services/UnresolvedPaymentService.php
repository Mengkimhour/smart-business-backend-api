<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Old Bakong KHQR payments (method "qr") without a final result.
 *
 * QR payments cannot be created any more and no bank is asked. Nothing here
 * runs by itself: a person looks at the bank account and then decides.
 * Until then the order stays open and its stock stays reserved.
 */
class UnresolvedPaymentService
{
    /** Kept in the database for old payments. New payments never use it. */
    public const HISTORICAL_METHOD = 'qr';

    public static function isUnresolved(Payment $payment): bool
    {
        return $payment->status === 'needs_review'
            || ($payment->status === 'pending' && $payment->method === self::HISTORICAL_METHOD);
    }

    /** Works for queries and for the "payments" relation of an order. */
    public static function whereUnresolved(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('status', 'needs_review')
            ->orWhere(fn (Builder $w) => $w->where('status', 'pending')->where('method', self::HISTORICAL_METHOD)));
    }

    /** Stops the cancellation of an order that the customer may have paid. */
    public function assertDecided(Sale $sale): void
    {
        if (self::whereUnresolved($sale->payments()->getQuery())->exists()) {
            abort(409, 'The customer may have paid this old QR order. Check the bank account, then approve or reject the payment.');
        }
    }

    /**
     * Manual decision about an old QR payment.
     * Approve needs the bank transaction reference as proof.
     */
    public function review(Payment $payment, User $user, bool $approve, ?string $reference, ?string $note): Payment
    {
        return DB::transaction(function () use ($payment, $user, $approve, $reference, $note) {
            $sale = Sale::query()->whereKey($payment->payable_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! self::isUnresolved($payment)) {
                abort(422, 'This payment is not waiting for a review.');
            }

            $review = ['reviewed_at' => now(), 'reviewed_by' => $user->id, 'review_notes' => $note];

            if ($approve) {
                if ($sale->status !== 'pending') {
                    abort(422, 'The order is already closed. Return the money and reject the payment.');
                }

                if (Payment::withoutGlobalScopes()->where('transaction_hash', $reference)->exists()) {
                    throw ValidationException::withMessages([
                        'reference' => ['This bank reference was already used for another payment.'],
                    ]);
                }

                $payment->update($review + [
                    'status' => 'paid', 'paid_at' => now(), 'reference' => mb_substr($reference, 0, 80), 'transaction_hash' => $reference,
                ]);
                $sale->update(['status' => 'completed', 'payment_status' => 'paid']);
            } elseif ($sale->status === 'pending') {
                app(OrderCancellationService::class)->cancel(
                    $sale->id, $user, ['reason' => mb_substr("Payment rejected: {$note}", 0, 255)], paymentDecided: true
                );
                $payment->refresh();
                $payment->update($review + ['status' => 'cancelled']);
            } else {
                // The customer paid for a closed order and got the money back.
                $payment->update($review + ['status' => 'refunded']);
            }

            ActivityLogger::record($approve ? 'payment.approved' : 'payment.rejected', $payment, [
                'order' => $sale->number, 'reference' => $reference, 'note' => $note,
            ]);

            return $payment->fresh();
        });
    }
}
