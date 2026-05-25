<?php

namespace Tests\Unit\Domain\Payment;

use App\Domain\Payment\Enums\PaymentState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentStateMachineTest extends TestCase
{
    #[Test]
    public function created_allows_transitions_to_processing_canceled_failed(): void
    {
        $allowed = PaymentState::Created->allowedTransitions();

        $this->assertContains(PaymentState::Processing, $allowed);
        $this->assertContains(PaymentState::Canceled, $allowed);
        $this->assertContains(PaymentState::Failed, $allowed);
    }

    #[Test]
    public function terminal_states_have_no_transitions(): void
    {
        $this->assertEmpty(PaymentState::Refunded->allowedTransitions());
        $this->assertEmpty(PaymentState::Failed->allowedTransitions());
        $this->assertEmpty(PaymentState::Canceled->allowedTransitions());
    }

    #[Test]
    #[DataProvider('validTransitions')]
    public function it_allows_valid_transitions(PaymentState $from, PaymentState $to): void
    {
        $this->assertTrue($from->canTransitionTo($to));
    }

    #[Test]
    #[DataProvider('invalidTransitions')]
    public function it_rejects_invalid_transitions(PaymentState $from, PaymentState $to): void
    {
        $this->assertFalse($from->canTransitionTo($to));
    }

    #[Test]
    public function terminal_states_are_correctly_identified(): void
    {
        $this->assertTrue(PaymentState::Refunded->isTerminal());
        $this->assertTrue(PaymentState::Failed->isTerminal());
        $this->assertTrue(PaymentState::Canceled->isTerminal());

        $this->assertFalse(PaymentState::Created->isTerminal());
        $this->assertFalse(PaymentState::Authorized->isTerminal());
        $this->assertFalse(PaymentState::Captured->isTerminal());
    }

    public static function validTransitions(): array
    {
        return [
            'created → processing'              => [PaymentState::Created,          PaymentState::Processing],
            'created → canceled'                => [PaymentState::Created,          PaymentState::Canceled],
            'created → failed'                  => [PaymentState::Created,          PaymentState::Failed],
            'processing → authorized'           => [PaymentState::Processing,       PaymentState::Authorized],
            'processing → failed'               => [PaymentState::Processing,       PaymentState::Failed],
            'authorized → captured'             => [PaymentState::Authorized,       PaymentState::Captured],
            'authorized → canceled'             => [PaymentState::Authorized,       PaymentState::Canceled],
            'authorized → disputed'             => [PaymentState::Authorized,       PaymentState::Disputed],
            'captured → partially_refunded'     => [PaymentState::Captured,         PaymentState::PartiallyRefunded],
            'captured → refunded'               => [PaymentState::Captured,         PaymentState::Refunded],
            'captured → disputed'               => [PaymentState::Captured,         PaymentState::Disputed],
            'partially_refunded → refunded'     => [PaymentState::PartiallyRefunded, PaymentState::Refunded],
            'disputed → refunded'               => [PaymentState::Disputed,         PaymentState::Refunded],
        ];
    }

    public static function invalidTransitions(): array
    {
        return [
            'created → authorized'        => [PaymentState::Created,    PaymentState::Authorized],
            'created → captured'          => [PaymentState::Created,    PaymentState::Captured],
            'processing → captured'       => [PaymentState::Processing, PaymentState::Captured],
            'authorized → refunded'       => [PaymentState::Authorized, PaymentState::Refunded],
            'refunded → captured'         => [PaymentState::Refunded,   PaymentState::Captured],
            'failed → processing'         => [PaymentState::Failed,     PaymentState::Processing],
            'canceled → authorized'       => [PaymentState::Canceled,   PaymentState::Authorized],
        ];
    }
}
