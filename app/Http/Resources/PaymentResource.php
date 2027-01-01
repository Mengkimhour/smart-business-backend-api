<?php

namespace App\Http\Resources;

use App\Models\Sale;
use App\Services\CurrencyService;
use App\Services\UnresolvedPaymentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * amount, received and change_given are in "currency".
 * amount_usd is the same amount in USD, as it is stored and used in reports.
 */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'business_id' => $this->business_id,
            'payable_type' => $this->payable_type,
            'payable_id' => $this->payable_id,
            'user_id' => $this->user_id,

            'method' => $this->method,
            'amount' => $this->amountInCurrency(),
            'currency' => $this->currency,
            'amount_usd' => $this->amount,
            'base_currency' => CurrencyService::BASE,
            'received' => $this->received,
            'change_given' => $this->change_given,
            'exchange_rate' => $this->exchange_rate,
            'reference' => $this->reference,

            'status' => $this->status,
            // Only filled for old Bakong KHQR payments.
            'qr_reference' => $this->qr_reference,
            'receipt_image' => $this->receipt_image,
            // Only while a manager has to decide about the payment.
            'review_notes' => $this->when(UnresolvedPaymentService::isUnresolved($this->resource), $this->review_notes),

            'paid_at' => $this->paid_at,
            'expired_at' => $this->expired_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function amountInCurrency(): string
    {
        // The amount that the customer really paid is saved on the order.
        if ($this->payable instanceof Sale && $this->payable->currency === $this->currency
            && $this->payable->total_in_currency !== null) {
            return (string) $this->payable->total_in_currency;
        }

        return app(CurrencyService::class)->fromBase(
            (string) $this->amount, (string) $this->currency, (string) ($this->exchange_rate ?? '0')
        );
    }
}
