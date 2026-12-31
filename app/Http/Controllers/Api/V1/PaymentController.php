<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Models\User;
use App\Services\Bakong\MockPaymentConfirmationService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    /**
     * Display a paginated list of payments.
     */
    public function index()
    {
        $user = request()->user();

        $payments = Payment::query()
            ->where('business_id', $user->business_id)
            ->latest()
            ->paginate(15);

        return ApiResponse::paginated(
            PaymentResource::collection($payments)
        );
    }

    /**
     * Display a specific payment.
     */
    public function show(int $id)
    {
        $user = request()->user();

        $payment = Payment::query()
            ->where('business_id', $user->business_id)
            ->findOrFail($id);

        return ApiResponse::success(
            new PaymentResource($payment)
        );
    }

    /**
     * Simulate a successful mock QR payment.
     */
    public function mockConfirm(
        int $id,
        Request $request,
        MockPaymentConfirmationService $confirmation
    ) {
        // Mock confirmation is only allowed in local/testing
        // environments when the configured Bakong driver is mock.
        if (
            ! app()->environment('local', 'testing')
            || config('services.bakong.driver') !== 'mock'
        ) {
            abort(404);
        }

        $user = $request->user();

        abort_unless($user instanceof User, 401);

        // Only allow access to payments belonging to this business.
        $payment = Payment::query()
            ->where('business_id', $user->business_id)
            ->findOrFail($id);

        $result = $confirmation->confirm($payment->id, $user);

        return ApiResponse::success([
            'payment' => new PaymentResource($result['payment']),
            'sale' => [
                'id' => $result['sale']->id,
                'number' => $result['sale']->number,
                'status' => $result['sale']->status,
                'payment_status' => $result['sale']->payment_status,
            ],
            'already_confirmed' => $result['already_confirmed'],
            'expired' => $result['expired'],
        ]);
    }
}
