<?php

namespace App\Domain\Payment\Enums;

enum PaymentState: string
{
    case Created = 'created';
    case Processing = 'processing';
    case Authorized = 'authorized';
    case Captured = 'captured';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case Failed = 'failed';
    case Canceled = 'canceled';
    case Disputed = 'disputed';

    /** @return PaymentState[] */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Created          => [self::Processing, self::Canceled, self::Failed],
            self::Processing       => [self::Authorized, self::Failed, self::Canceled],
            self::Authorized       => [self::Captured, self::Canceled, self::Failed, self::Disputed],
            self::Captured         => [self::PartiallyRefunded, self::Refunded, self::Disputed],
            self::PartiallyRefunded => [self::PartiallyRefunded, self::Refunded, self::Disputed],
            self::Disputed         => [self::Captured, self::Refunded],
            self::Refunded, self::Failed, self::Canceled => [],
        };
    }

    public function isTerminal(): bool
    {
        return $this->allowedTransitions() === [];
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }
}
