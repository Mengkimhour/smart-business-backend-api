<?php

namespace App\Services\Bakong;

use App\Contracts\BakongGateway;
use App\Models\Business;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\NotificationService;
use App\Services\SaleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Everything the shop needs around a QR payment: availability, checking, cancelling and manual review. */
class BakongPaymentService
{
    /** Real payments are possible only when all of these are set on purpose. */
    public static function productionIsEnabled(): bool
    {
        return config('services.bakong.driver') === 'production'
            && (bool) config('services.bakong.production_enabled')
            && app()->environment('production');
    }

    /** @return array{enabled: bool, mode: ?string, reason: ?string} */
    public function availability(Business $business): array
    {
        $driver = config('services.bakong.driver', 'mock');
        $no = fn (string $reason) => ['enabled' => false, 'mode' => null, 'reason' => $reason];

        if (app()->environment('testing') || ($driver === 'mock' && app()->environment('local'))) {
            return ['enabled' => true, 'mode' => 'mock', 'reason' => null];
        }

        $allowed = ($driver === 'sit' && app()->environment('local', 'staging')) || self::productionIsEnabled();

        if (! $allowed) {
            return $no('not_available');
        }

        if (trim((string) config('services.bakong.token')) === '') {
            return $no('not_configured');
        }

        if (! $business->bakong_account_id || ! $business->bakong_merchant_name || ! $business->bakong_merchant_city) {
            return $no('merchant_incomplete');
        }

        return ['enabled' => true, 'mode' => $driver, 'reason' => null];
    }

    public function assertAvailable(Business $business): void
    {
        $messages = [
            'not_available' => 'QR payment is not available. Please use cash, card or bank transfer.',
            'not_configured' => 'QR payment is not set up on the server. Please use another payment method.',
            'merchant_incomplete' => 'Complete the Bakong merchant details in Settings before you use QR payment.',
        ];
        $status = $this->availability($business);

        if (! $status['enabled']) {
            throw ValidationException::withMessages(['payment_method' => [$messages[$status['reason']]]]);
        }
    }

    public function createKhqr(string $amount, string $currency, string $reference, Business $business): array
    {
        try {
            return app(BakongGateway::class)->createKhqr($amount, $currency, $reference, $business);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            if ($exception instanceof HttpExceptionInterface) {
                throw $exception;
            }

            Log::error('Bakong QR code could not be created.', ['message' => $exception->getMessage()]);

            throw ValidationException::withMessages([
                'payment_method' => ['The QR code could not be created. Please use another payment method.'],
            ]);
        }
    }

    /**
     * Called by the POS every few seconds while the QR code is on the screen.
     * The bank is asked at most once every 3 seconds per payment.
     */
    public function check(Payment $payment): Payment
    {
        $recently = $payment->last_checked_at !== null && $payment->last_checked_at->gt(now()->subSeconds(3));

        if ($payment->status === 'pending' && ! $recently) {
            $outcome = app(BakongPaymentExpiryService::class)->reconcile($payment->id);
            $payment->refresh();

            if ($outcome === 'paid' && $payment->payable instanceof Sale) {
                rescue(fn () => app(NotificationService::class)->newOrder($payment->payable));
            }
        }

        return $payment;
    }

    /** Stops the cancellation of a QR order that was paid, or that may have been paid. */
    public function assertCanCancel(Sale $sale): void
    {
        if ($sale->status !== 'pending') {
            return;
        }

        $payment = $sale->payments()->where('method', 'qr')->whereIn('status', ['pending', 'needs_review'])->first();

        if (! $payment) {
            return;
        }

        if ($payment->status === 'needs_review') {
            abort(409, 'This QR payment needs a review. Approve or reject the payment instead of cancelling the order.');
        }

        try {
            $outcome = app(BakongPaymentExpiryService::class)->reconcile($payment->id);
        } catch (InvalidArgumentException) {
            // The Bakong driver is not allowed on this server, so nobody can ask the bank.
            $outcome = 'uncertain';
        }

        if ($outcome === 'paid') {
            abort(409, 'The customer has already paid this order. It is now completed. Use a refund to return the money.');
        }

        if (in_array($outcome, ['uncertain', 'needs_review'], true)) {
            abort(409, 'The bank cannot confirm the payment status now. Please try again in a few minutes.');
        }
    }

    /**
     * Manual decision for a payment without a clear bank answer.
     * Approve needs the bank transaction reference as proof.
     */
    public function review(Payment $payment, User $user, bool $approve, ?string $reference, ?string $note): Payment
    {
        return DB::transaction(function () use ($payment, $user, $approve, $reference, $note) {
            $sale = Sale::query()->whereKey($payment->payable_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== 'needs_review') {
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
            } else {
                if ($sale->status === 'pending') {
                    app(SaleService::class)->cancel($sale, $user, askBank: false);
                    $payment->refresh();
                    $payment->update($review + ['status' => 'cancelled', 'final_checked_at' => now()]);
                } else {
                    // The customer paid for a closed order and got the money back.
                    $payment->update($review + ['status' => 'refunded']);
                }
            }

            ActivityLogger::record($approve ? 'payment.approved' : 'payment.rejected', $payment, [
                'order' => $sale->number, 'reference' => $reference, 'note' => $note,
            ]);

            return $payment->fresh();
        });
    }
}
