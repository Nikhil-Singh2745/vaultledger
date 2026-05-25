<?php

namespace App\Services;

use App\Domain\Payment\Enums\PaymentState;
use App\Models\Payment;
use App\Models\PaymentEvent;
use Illuminate\Http\Request;

class EventProjector
{
    public function recordEvent(
        Payment $payment,
        string $eventType,
        array $data = [],
    ): PaymentEvent {
        return PaymentEvent::create([
            'payment_id'     => $payment->id,
            'type'           => $eventType,
            'payload'        => array_merge([
                'status_from'       => $data['status_from'] ?? null,
                'status_to'         => $payment->status->value,
                'amount'            => $payment->amount,
                'currency'          => $payment->currency,
                'authorized_amount' => $payment->authorized_amount,
                'captured_amount'   => $payment->captured_amount,
                'refunded_amount'   => $payment->refunded_amount,
            ], $data),
            'event_metadata' => [
                'ip'              => request()?->ip(),
                'timestamp'       => now()->timestamp,
                'idempotency_key' => request()?->header('Idempotency-Key'),
            ],
        ]);
    }

    /**
     * Replays all events for a payment to reconstruct its state from scratch.
     * Returns an unsaved Payment instance representing the rebuilt state.
     */
    public function rebuildFromEvents(string $paymentId): Payment
    {
        $events = PaymentEvent::where('payment_id', $paymentId)
            ->orderBy('created_at')
            ->get();

        $projection = new Payment(['id' => $paymentId]);

        foreach ($events as $event) {
            $payload = $event->payload;

            match ($event->type) {
                'payment.created' => $this->applyCreated($projection, $payload),
                'payment.processing' => $projection->status = PaymentState::Processing,
                'payment.authorized' => $this->applyAuthorized($projection, $payload),
                'payment.captured' => $this->applyCaptured($projection, $payload),
                'payment.partially_refunded' => $this->applyRefund($projection, $payload),
                'payment.refunded' => $this->applyRefunded($projection, $payload),
                'payment.failed' => $this->applyFailed($projection, $payload),
                'payment.canceled' => $this->applyCanceled($projection, $payload),
                'payment.disputed' => $projection->status = PaymentState::Disputed,
                default => null,
            };
        }

        return $projection;
    }

    /**
     * Compares the rebuilt event-sourced state against the stored projection.
     * Returns true if consistent, false if diverged.
     */
    public function verifyProjection(Payment $payment): bool
    {
        $rebuilt = $this->rebuildFromEvents($payment->id);

        return $rebuilt->status === $payment->status
            && $rebuilt->authorized_amount === $payment->authorized_amount
            && $rebuilt->captured_amount   === $payment->captured_amount
            && $rebuilt->refunded_amount   === $payment->refunded_amount;
    }

    private function applyCreated(Payment $projection, array $payload): void
    {
        $projection->amount         = $payload['amount'];
        $projection->currency       = $payload['currency'];
        $projection->status         = PaymentState::Created;
        $projection->authorized_amount = 0;
        $projection->captured_amount   = 0;
        $projection->refunded_amount   = 0;
    }

    private function applyAuthorized(Payment $projection, array $payload): void
    {
        $projection->status            = PaymentState::Authorized;
        $projection->authorized_amount = $payload['authorized_amount'];
    }

    private function applyCaptured(Payment $projection, array $payload): void
    {
        $projection->status          = PaymentState::Captured;
        $projection->captured_amount = $payload['captured_amount'];
    }

    private function applyRefund(Payment $projection, array $payload): void
    {
        $projection->status          = PaymentState::PartiallyRefunded;
        $projection->refunded_amount = $payload['refunded_amount'];
    }

    private function applyRefunded(Payment $projection, array $payload): void
    {
        $projection->status          = PaymentState::Refunded;
        $projection->refunded_amount = $payload['refunded_amount'];
    }

    private function applyFailed(Payment $projection, array $payload): void
    {
        $projection->status         = PaymentState::Failed;
        $projection->failure_reason = $payload['failure_reason'] ?? null;
    }

    private function applyCanceled(Payment $projection, array $payload): void
    {
        $projection->status      = PaymentState::Canceled;
        $projection->canceled_at = now();
    }
}
