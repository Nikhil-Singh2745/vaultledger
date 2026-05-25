<?php

namespace App\Services;

use App\Domain\Payment\Enums\PaymentMethod;
use App\Domain\Payment\Enums\PaymentState;
use App\Domain\Payment\StateMachine\PaymentStateMachine;
use App\Domain\Payment\ValueObjects\Money;
use App\Jobs\DeliverWebhookJob;
use App\Models\Payment;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use RuntimeException;

class PaymentOrchestrator
{
    private const ALLOWED_CURRENCIES = ['usd', 'eur', 'gbp', 'cad', 'aud', 'jpy'];

    public function __construct(
        private readonly PaymentStateMachine $stateMachine,
        private readonly EventProjector $projector,
        private readonly SimulatedGateway $gateway,
    ) {}

    public function createPayment(array $data): Payment
    {
        $this->validateCreation($data);

        $payment = Payment::create([
            'amount'         => $data['amount'],
            'currency'       => strtoupper($data['currency']),
            'payment_method' => isset($data['payment_method']) ? PaymentMethod::from($data['payment_method']) : null,
            'description'    => $data['description'] ?? null,
            'metadata'       => $data['metadata'] ?? null,
            'status'         => PaymentState::Created,
        ]);

        $this->projector->recordEvent($payment, 'payment.created');

        $this->dispatchWebhookEvent('payment.created', $payment);

        return $payment;
    }

    public function authorizePayment(Payment $payment): Payment
    {
        // Default to card when no payment method was attached at creation
        if (is_null($payment->payment_method)) {
            $payment->payment_method = PaymentMethod::Card;
            $payment->save();
        }

        // Move to processing first
        $payment = $this->stateMachine->startProcessing($payment);
        $this->dispatchWebhookEvent('payment.processing', $payment);

        // Hit the simulated gateway
        $response = $this->gateway->authorize($payment);

        if (!$response->success && !$response->requires3ds) {
            $payment = $this->stateMachine->fail($payment, $response->errorMessage ?? 'Payment declined.');
            $this->dispatchWebhookEvent('payment.failed', $payment);
            return $payment;
        }

        if ($response->requires3ds) {
            $payment->three_d_secure_status = 'pending';
            $payment->save();
            return $payment;
        }

        $amount  = $payment->toMoney();
        $payment = $this->stateMachine->authorize($payment, $amount);
        $payment->gateway_reference = $response->reference;
        $payment->save();

        $this->dispatchWebhookEvent('payment.authorized', $payment);

        return $payment;
    }

    public function confirm3DSecure(Payment $payment, bool $authenticated): Payment
    {
        if ($authenticated) {
            $amount  = $payment->toMoney();
            $payment = $this->stateMachine->authorize($payment, $amount);

            $payment->three_d_secure_status = 'authenticated';
            $payment->save();

            $this->dispatchWebhookEvent('payment.authorized', $payment);
        } else {
            $payment->three_d_secure_status = 'failed';
            $payment->save();

            $payment = $this->stateMachine->fail($payment, '3D Secure authentication failed.');
            $this->dispatchWebhookEvent('payment.failed', $payment);
        }

        return $payment;
    }

    public function capturePayment(Payment $payment, ?int $amountInCents = null): Payment
    {
        $captureAmount = $amountInCents !== null
            ? Money::of($amountInCents, $payment->currency)
            : $payment->remainingCapturable();

        $response = $this->gateway->capture($payment, $captureAmount);

        if (!$response->success) {
            throw new RuntimeException("Gateway capture failed: {$response->errorMessage}");
        }

        $payment = $this->stateMachine->capture($payment, $captureAmount);

        $this->dispatchWebhookEvent('payment.captured', $payment);

        return $payment;
    }

    public function refundPayment(Payment $payment, ?int $amountInCents = null): Payment
    {
        $refundAmount = $amountInCents !== null
            ? Money::of($amountInCents, $payment->currency)
            : $payment->remainingRefundable();

        $response = $this->gateway->refund($payment, $refundAmount);

        if (!$response->success) {
            throw new RuntimeException("Gateway refund failed: {$response->errorMessage}");
        }

        $payment = $this->stateMachine->refund($payment, $refundAmount);

        $eventType = $payment->status === PaymentState::Refunded
            ? 'payment.refunded'
            : 'payment.partially_refunded';

        $this->dispatchWebhookEvent($eventType, $payment);

        return $payment;
    }

    public function cancelPayment(Payment $payment): Payment
    {
        if ($payment->status === PaymentState::Authorized) {
            $this->gateway->void($payment);
        }

        $payment = $this->stateMachine->cancel($payment);

        $this->dispatchWebhookEvent('payment.canceled', $payment);

        return $payment;
    }

    private function dispatchWebhookEvent(string $eventType, Payment $payment): void
    {
        $endpoints = WebhookEndpoint::where('is_active', true)
            ->get()
            ->filter(fn ($endpoint) => $endpoint->subscribesTo($eventType));

        foreach ($endpoints as $endpoint) {
            DeliverWebhookJob::dispatch($endpoint, $eventType, $payment->toWebhookPayload());
        }
    }

    private function validateCreation(array $data): void
    {
        if (empty($data['amount']) || !is_int($data['amount']) || $data['amount'] <= 0) {
            throw new InvalidArgumentException('Amount must be a positive integer (in cents).');
        }

        $currency = strtolower($data['currency'] ?? '');
        if (!in_array($currency, self::ALLOWED_CURRENCIES, true)) {
            throw new InvalidArgumentException(
                'Currency must be one of: ' . implode(', ', self::ALLOWED_CURRENCIES)
            );
        }
    }
}
