<?php

namespace App\Domain\Payment\StateMachine;

use App\Domain\Payment\Enums\PaymentState;
use App\Domain\Payment\ValueObjects\Money;
use App\Exceptions\TransitionGuardException;
use App\Models\Payment;

class TransitionGuard
{
    public static function validate(Payment $payment, PaymentState $target, array $context = []): void
    {
        match ($target) {
            PaymentState::Processing       => self::guardProcessing($payment),
            PaymentState::Captured         => self::guardCapture($payment, $context),
            PaymentState::PartiallyRefunded,
            PaymentState::Refunded         => self::guardRefund($payment, $context),
            PaymentState::Canceled         => self::guardCancel($payment),
            default                        => null,
        };
    }

    private static function guardProcessing(Payment $payment): void
    {
        if (empty($payment->payment_method)) {
            throw new TransitionGuardException(
                'missing_payment_method',
                'A payment method is required before processing.'
            );
        }
    }

    private static function guardCapture(Payment $payment, array $context): void
    {
        if ($payment->isAuthorizationExpired()) {
            throw new TransitionGuardException(
                'authorization_expired',
                'The payment authorization has expired and can no longer be captured.'
            );
        }

        if (isset($context['amount'])) {
            $captureAmount = $context['amount'];
            $capturable    = $payment->remainingCapturable();

            if ($captureAmount->greaterThan($capturable)) {
                throw new TransitionGuardException(
                    'capture_amount_exceeds_authorization',
                    "Cannot capture {$captureAmount} when only {$capturable} is available."
                );
            }

            if (!$captureAmount->isPositive()) {
                throw new TransitionGuardException(
                    'invalid_capture_amount',
                    'Capture amount must be greater than zero.'
                );
            }
        }
    }

    private static function guardRefund(Payment $payment, array $context): void
    {
        if (isset($context['amount'])) {
            $refundAmount  = $context['amount'];
            $refundable    = $payment->remainingRefundable();

            if ($refundAmount->greaterThan($refundable)) {
                throw new TransitionGuardException(
                    'refund_amount_exceeds_captured',
                    "Cannot refund {$refundAmount} when only {$refundable} is available."
                );
            }

            if (!$refundAmount->isPositive()) {
                throw new TransitionGuardException(
                    'invalid_refund_amount',
                    'Refund amount must be greater than zero.'
                );
            }
        }
    }

    private static function guardCancel(Payment $payment): void
    {
        if ($payment->captured_amount > 0) {
            throw new TransitionGuardException(
                'cannot_cancel_captured_payment',
                'A payment that has been captured cannot be canceled. Issue a refund instead.'
            );
        }
    }
}
