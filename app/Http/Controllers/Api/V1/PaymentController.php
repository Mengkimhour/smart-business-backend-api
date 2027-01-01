<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use App\Services\Bakong\BakongPaymentService;
use App\Services\Bakong\MockPaymentConfirmationService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PaymentController extends Controller
{
    /**
     * Display a paginated list of payments.
     */
    public function index()
    {
        $user = request()->user();

        $filters = request()->validate([
            'status' => ['nullable', 'in:all,pending,paid,expired,refunded,cancelled,needs_review'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $payments = Payment::query()
            ->with('payable')
            ->where('business_id', $user->business_id)
            ->when(($filters['status'] ?? 'all') !== 'all', fn ($q) => $q->where('status', $filters['status']))
            ->latest()
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 15);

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

    /** Ask the bank for the status of a QR payment. The POS calls this while the QR code is shown. */
    public function check(int $id, BakongPaymentService $bakong)
    {
        $payment = $this->qrPayment($id);

        try {
            $payment = $bakong->check($payment);
        } catch (InvalidArgumentException) {
            abort(503, 'QR payments cannot be checked on this server now.');
        }

        return ApiResponse::success($this->withSale($payment));
    }

    /** A manager approves or rejects a payment without a clear bank answer. */
    public function review(int $id, Request $request, BakongPaymentService $bakong)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reference' => ['required_if:decision,approve', 'nullable', 'string', 'max:80'],
            'note' => ['required', 'string', 'max:500'],
        ]);
        $approve = $data['decision'] === 'approve';

        abort_unless(
            $request->user()->hasPermission($approve ? 'payments.approve' : 'payments.reject'),
            403,
            'You do not have permission to perform this action.'
        );

        $payment = $bakong->review(
            $this->qrPayment($id), $request->user(), $approve, $data['reference'] ?? null, $data['note']
        );

        return ApiResponse::success($this->withSale($payment), $approve ? 'Payment approved' : 'Payment rejected');
    }

    private function qrPayment(int $id): Payment
    {
        return Payment::query()
            ->where('business_id', request()->user()->business_id)
            ->where('method', 'qr')
            ->where('payable_type', Sale::class)
            ->findOrFail($id);
    }

    private function withSale(Payment $payment): array
    {
        $sale = Sale::query()->findOrFail($payment->payable_id);

        return [
            'payment' => new PaymentResource($payment),
            'sale' => $sale->only('id', 'number', 'status', 'payment_status'),
        ];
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
