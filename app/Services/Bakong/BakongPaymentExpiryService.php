<?php

namespace App\Services\Bakong;

use App\Models\Payment;
use App\Models\Sale;
use App\Services\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class BakongPaymentExpiryService
{
    public function __construct(private InventoryService $inventory) {}

    public function expirePending(): int
    {
        $paymentIds = Payment::withoutGlobalScopes()
            ->where('method', 'qr')
            ->where('status', 'pending')
            ->where('payable_type', Sale::class)
            ->whereNotNull('qr_data')
            ->whereNotNull('expired_at')
            ->where('expired_at', '<=', now())
            ->pluck('id');

        $expiredCount = 0;

        foreach ($paymentIds as $paymentId) {
            try {
                $expired = DB::transaction(function () use ($paymentId) {
                    $paymentCandidate = Payment::withoutGlobalScopes()
                        ->whereKey($paymentId)
                        ->first();

                    if (
                        ! $paymentCandidate
                        || $paymentCandidate->payable_type !== Sale::class
                    ) {
                        return false;
                    }

                    $sale = Sale::withoutGlobalScopes()
                        ->where('business_id', $paymentCandidate->business_id)
                        ->whereKey($paymentCandidate->payable_id)
                        ->lockForUpdate()
                        ->first();

                    if (! $sale) {
                        return false;
                    }

                    $payment = Payment::withoutGlobalScopes()
                        ->whereKey($paymentId)
                        ->lockForUpdate()
                        ->first();

                    if (! $payment) {
                        return false;
                    }

                    return $this->expireLocked(
                        $payment,
                        $sale,
                        $payment->user_id
                    );
                });
            } catch (Throwable $exception) {
                Log::error('Failed to expire pending Bakong payment.', [
                    'payment_id' => $paymentId,
                    'exception_class' => get_class($exception),
                    'exception_message' => $exception->getMessage(),
                ]);

                continue;
            }

            if ($expired) {
                $expiredCount++;
            }
        }

        return $expiredCount;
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
