<?php

namespace App\Domain\Payment\StateMachine;

use App\Domain\Ledger\Services\LedgerService;
use App\Domain\Payment\Enums\PaymentState;
use App\Domain\Payment\ValueObjects\Money;
use App\Exceptions\InvalidTransitionException;
use App\Models\Payment;
use App\Services\EventProjector;
use Illuminate\Support\Facades\DB;

class PaymentStateMachine
{
    public function __construct(
        private readonly EventProjector $projector,
        private readonly LedgerService $ledger,
    ) {}

    /**
     * Core transition method.
     *
     * Validates the transition, runs guards, then atomically:
     *  1. Updates the payment projection
     *  2. Records the immutable event
     *  3. Records ledger entries
     *
     * Webhook dispatch happens OUTSIDE the DB transaction (see PaymentOrchestrator).
     */
    public function transition(Payment $payment, PaymentState $target, array $context = []): Payment
    {
        if (!$payment->status->canTransitionTo($target)) {
            throw new InvalidTransitionException($payment->status->value, $target->value);
        }

        TransitionGuard::validate($payment, $target, $context);

        DB::transaction(function () use ($payment, $target, $context): void {
            $statusFrom = $payment->status->value;
            $this->applyTransition($payment, $target, $context);
            $payment->save();

            $this->projector->recordEvent($payment, 'payment.' . $target->value, [
                'status_from'    => $statusFrom,
                'failure_reason' => $context['failure_reason'] ?? null,
                'dispute_reason' => $context['dispute_reason'] ?? null,
            ]);

            $this->recordLedgerEntries($payment, $target, $context);
        });

        return $payment->fresh();
    }

    public function authorize(Payment $payment, Money $amount): Payment
    {
        return $this->transition($payment, PaymentState::Authorized, [
            'authorized_amount' => $amount,
        ]);
    }

    public function capture(Payment $payment, ?Money $amount = null): Payment
    {
        $amount ??= $payment->remainingCapturable();

        return $this->transition($payment, PaymentState::Captured, [
            'amount' => $amount,
        ]);
    }

    public function refund(Payment $payment, ?Money $amount = null): Payment
    {
        $amount ??= $payment->remainingRefundable();

        $newRefunded = $payment->refunded_amount + $amount->amount;
        $targetState = $newRefunded >= $payment->captured_amount
            ? PaymentState::Refunded
            : PaymentState::PartiallyRefunded;

        return $this->transition($payment, $targetState, [
            'amount' => $amount,
        ]);
    }

    public function cancel(Payment $payment): Payment
    {
        return $this->transition($payment, PaymentState::Canceled);
    }

    public function fail(Payment $payment, string $reason): Payment
    {
        return $this->transition($payment, PaymentState::Failed, [
            'failure_reason' => $reason,
        ]);
    }

    public function dispute(Payment $payment, string $reason): Payment
    {
        return $this->transition($payment, PaymentState::Disputed, [
            'dispute_reason' => $reason,
        ]);
    }

    public function startProcessing(Payment $payment): Payment
    {
        return $this->transition($payment, PaymentState::Processing);
    }

    private function applyTransition(Payment $payment, PaymentState $target, array $context): void
    {
        $payment->status = $target;

        match ($target) {
            PaymentState::Authorized => $this->applyAuthorized($payment, $context),
            PaymentState::Captured   => $this->applyCaptured($payment, $context),
            PaymentState::PartiallyRefunded,
            PaymentState::Refunded   => $this->applyRefunded($payment, $context),
            PaymentState::Failed     => $payment->failure_reason = $context['failure_reason'] ?? 'unknown',
            PaymentState::Canceled   => $payment->canceled_at = now(),
            default                  => null,
        };
    }

    private function applyAuthorized(Payment $payment, array $context): void
    {
        /** @var Money $amount */
        $amount = $context['authorized_amount'];
        $payment->authorized_amount  = $amount->amount;
        $payment->gateway_reference  = $context['gateway_reference'] ?? null;
        $payment->expires_at         = now()->addMinutes(30);
    }

    private function applyCaptured(Payment $payment, array $context): void
    {
        /** @var Money $amount */
        $amount = $context['amount'];
        $payment->captured_amount += $amount->amount;
    }

    private function applyRefunded(Payment $payment, array $context): void
    {
        /** @var Money $amount */
        $amount = $context['amount'];
        $payment->refunded_amount += $amount->amount;
    }

    private function recordLedgerEntries(Payment $payment, PaymentState $target, array $context): void
    {
        match ($target) {
            PaymentState::Authorized       => $this->ledger->recordAuthorization($payment),
            PaymentState::Captured         => $this->ledger->recordCapture($payment, $context['amount']),
            PaymentState::PartiallyRefunded,
            PaymentState::Refunded         => $this->ledger->recordRefund($payment, $context['amount']),
            PaymentState::Canceled         => $this->ledger->recordCancelation($payment),
            default                        => null,
        };
    }
}
