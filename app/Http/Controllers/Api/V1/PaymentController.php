<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\PaymentOrchestrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentOrchestrator $orchestrator,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount'         => ['required', 'integer', 'min:1'],
            'currency'       => ['required', 'string', 'size:3'],
            'payment_method' => ['nullable', 'string', 'in:card,bank_transfer,wallet'],
            'description'    => ['nullable', 'string', 'max:500'],
            'metadata'       => ['nullable', 'array'],
        ]);

        $payment = $this->orchestrator->createPayment($data);

        return response()->json($this->format($payment), 201);
    }

    public function show(Payment $payment): JsonResponse
    {
        return response()->json($this->format($payment));
    }

    public function authorize(Payment $payment): JsonResponse
    {
        $payment = $this->orchestrator->authorizePayment($payment);

        return response()->json($this->format($payment));
    }

    public function capture(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
        ]);

        $payment = $this->orchestrator->capturePayment($payment, $data['amount'] ?? null);

        return response()->json($this->format($payment));
    }

    public function refund(Request $request, Payment $payment): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
        ]);

        $payment = $this->orchestrator->refundPayment($payment, $data['amount'] ?? null);

        return response()->json($this->format($payment));
    }

    public function cancel(Payment $payment): JsonResponse
    {
        $payment = $this->orchestrator->cancelPayment($payment);

        return response()->json($this->format($payment));
    }

    public function events(Payment $payment): JsonResponse
    {
        $events = $payment->events()->get()->map(fn ($event) => [
            'id'         => $event->id,
            'object'     => 'event',
            'type'       => $event->type,
            'payload'    => $event->payload,
            'created_at' => $event->created_at->timestamp,
        ]);

        return response()->json([
            'object'      => 'list',
            'data'        => $events,
            'total_count' => $events->count(),
            'has_more'    => false,
        ]);
    }

    private function format(Payment $payment): array
    {
        return [
            'id'                    => $payment->external_id,
            'object'                => 'payment',
            'amount'                => $payment->amount,
            'currency'              => strtolower($payment->currency),
            'status'                => $payment->status->value,
            'payment_method'        => $payment->payment_method?->value,
            'description'           => $payment->description,
            'metadata'              => $payment->metadata ?? (object) [],
            'authorized_amount'     => $payment->authorized_amount,
            'captured_amount'       => $payment->captured_amount,
            'refunded_amount'       => $payment->refunded_amount,
            'three_d_secure_status' => $payment->three_d_secure_status,
            'gateway_reference'     => $payment->gateway_reference,
            'failure_reason'        => $payment->failure_reason,
            'created_at'            => $payment->created_at?->timestamp,
            'canceled_at'           => $payment->canceled_at?->timestamp,
            'expires_at'            => $payment->expires_at?->timestamp,
        ];
    }
}
