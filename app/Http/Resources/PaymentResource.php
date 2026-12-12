<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'amount' => $this->amount,
            'received' => $this->received,
            'change_given' => $this->change_given,
            'currency' => $this->currency,
            'exchange_rate' => $this->exchange_rate,
            'reference' => $this->reference,

            'status' => $this->status,
            'qr_reference' => $this->qr_reference,
            'receipt_image' => $this->receipt_image,

            'paid_at' => $this->paid_at,
            'expired_at' => $this->expired_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
