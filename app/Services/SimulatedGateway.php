<?php

namespace App\Services;

use App\Domain\Payment\ValueObjects\Money;
use App\Models\Payment;
use Illuminate\Support\Str;
use RuntimeException;

readonly class GatewayResponse
{
    public function __construct(
        public bool $success,
        public string $reference,
        public bool $requires3ds = false,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
    ) {}
}

/**
 * Deterministic fake payment gateway. Behavior is driven by the last two digits
 * of the payment amount so tests can control outcomes predictably.
 *
 * Amount ending in:
 *   00 → success
 *   99 → requires 3D Secure
 *   66 → hard decline
 *   77 → gateway timeout (exception)
 *   anything else → success (with small simulated latency)
 */
class SimulatedGateway
{
    public function authorize(Payment $payment): GatewayResponse
    {
        $suffix = $payment->amount % 100;

        return match ($suffix) {
            66 => new GatewayResponse(
                success: false,
                reference: '',
                errorCode: 'card_declined',
                errorMessage: 'Your card was declined.',
            ),
            77 => throw new RuntimeException('Gateway timeout: no response from payment network.'),
            99 => new GatewayResponse(
                success: true,
                reference: $this->makeRef('auth'),
                requires3ds: true,
            ),
            default => new GatewayResponse(
                success: true,
                reference: $this->makeRef('auth'),
            ),
        };
    }

    public function capture(Payment $payment, Money $amount): GatewayResponse
    {
        return new GatewayResponse(
            success: true,
            reference: $this->makeRef('cap'),
        );
    }

    public function refund(Payment $payment, Money $amount): GatewayResponse
    {
        return new GatewayResponse(
            success: true,
            reference: $this->makeRef('ref'),
        );
    }

    public function void(Payment $payment): GatewayResponse
    {
        return new GatewayResponse(
            success: true,
            reference: $this->makeRef('void'),
        );
    }

    private function makeRef(string $prefix): string
    {
        return $prefix . '_' . Str::lower(Str::random(16));
    }
}
