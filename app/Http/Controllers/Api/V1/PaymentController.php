<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Models\Sale;
use App\Services\UnresolvedPaymentService;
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

    /** A manager approves or rejects an old QR payment that has no final result. No bank is asked. */
    public function review(int $id, Request $request, UnresolvedPaymentService $payments)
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

        $payment = $payments->review(
            $this->oldQrPayment($id), $request->user(), $approve, $data['reference'] ?? null, $data['note']
        );

        return ApiResponse::success($this->withSale($payment), $approve ? 'Payment approved' : 'Payment rejected');
    }

    private function oldQrPayment(int $id): Payment
    {
        return Payment::query()
            ->where('business_id', request()->user()->business_id)
            ->where('method', UnresolvedPaymentService::HISTORICAL_METHOD)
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
}
