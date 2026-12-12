<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Support\ApiResponse;

class PaymentController extends Controller
{
    /**
     * Display a paginated list of payments.
     */
    public function index()
    {
        $payments = Payment::latest()->paginate(15);

        return ApiResponse::paginated(
            PaymentResource::collection($payments)
        );
    }

    /**
     * Display a specific payment.
     */
    public function show(int $id)
    {
        $payment = Payment::findOrFail($id);

        return ApiResponse::success(
            new PaymentResource($payment)
        );
    }
}
