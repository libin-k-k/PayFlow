<?php

namespace Tests\Unit;

use App\Modules\Payments\Domain\Enums\PaymentStatus;
use App\Modules\Payments\Domain\Exceptions\InvalidPaymentTransitionException;
use App\Modules\Payments\Domain\PaymentStateMachine;
use PHPUnit\Framework\TestCase;

class PaymentStateMachineTest extends TestCase
{
    public function test_allows_valid_lifecycle_and_timeout_recovery_transitions(): void
    {
        $machine = new PaymentStateMachine;

        $this->assertTrue($machine->canTransition(PaymentStatus::CREATED, PaymentStatus::PROCESSING));
        $this->assertTrue($machine->canTransition(PaymentStatus::PROCESSING, PaymentStatus::AUTHORIZED));
        $this->assertTrue($machine->canTransition(PaymentStatus::AUTHORIZED, PaymentStatus::CAPTURED));

        // Timeout recovery path: PROCESSING -> UNKNOWN -> CAPTURED or FAILED
        $this->assertTrue($machine->canTransition(PaymentStatus::PROCESSING, PaymentStatus::UNKNOWN));
        $this->assertTrue($machine->canTransition(PaymentStatus::UNKNOWN, PaymentStatus::CAPTURED));
        $this->assertTrue($machine->canTransition(PaymentStatus::UNKNOWN, PaymentStatus::FAILED));
        $this->assertTrue($machine->canTransition(PaymentStatus::PROCESSING, PaymentStatus::PENDING));
        $this->assertTrue($machine->canTransition(PaymentStatus::PENDING, PaymentStatus::CAPTURED));
    }

    public function test_rejects_illegal_transitions_from_terminal_or_skipped_states(): void
    {
        $machine = new PaymentStateMachine;

        $this->assertFalse($machine->canTransition(PaymentStatus::CREATED, PaymentStatus::CAPTURED));
        $this->assertFalse($machine->canTransition(PaymentStatus::CAPTURED, PaymentStatus::FAILED));
        $this->assertFalse($machine->canTransition(PaymentStatus::FAILED, PaymentStatus::CAPTURED));
        $this->assertFalse($machine->canTransition(PaymentStatus::CANCELLED, PaymentStatus::PROCESSING));

        $this->expectException(InvalidPaymentTransitionException::class);
        $machine->assertCanTransition(PaymentStatus::CAPTURED, PaymentStatus::FAILED);
    }
}
