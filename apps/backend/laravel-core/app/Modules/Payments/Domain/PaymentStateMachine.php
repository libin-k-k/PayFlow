<?php

namespace App\Modules\Payments\Domain;

use App\Modules\Payments\Domain\Enums\PaymentStatus;
use App\Modules\Payments\Domain\Exceptions\InvalidPaymentTransitionException;

final class PaymentStateMachine
{
    /**
     * @var array<string, list<PaymentStatus>>
     */
    private const ALLOWED_TRANSITIONS = [
        PaymentStatus::CREATED->value => [
            PaymentStatus::PROCESSING,
            PaymentStatus::CANCELLED,
            PaymentStatus::EXPIRED,
        ],
        PaymentStatus::PROCESSING->value => [
            PaymentStatus::AUTHORIZED,
            PaymentStatus::CAPTURED,
            PaymentStatus::FAILED,
            PaymentStatus::CANCELLED,
            PaymentStatus::UNKNOWN,
            PaymentStatus::PENDING,
            PaymentStatus::EXPIRED,
        ],
        PaymentStatus::AUTHORIZED->value => [
            PaymentStatus::CAPTURED,
            PaymentStatus::CANCELLED,
            PaymentStatus::FAILED,
            PaymentStatus::EXPIRED,
        ],
        PaymentStatus::UNKNOWN->value => [
            PaymentStatus::AUTHORIZED,
            PaymentStatus::CAPTURED,
            PaymentStatus::FAILED,
            PaymentStatus::PENDING,
        ],
        PaymentStatus::PENDING->value => [
            PaymentStatus::AUTHORIZED,
            PaymentStatus::CAPTURED,
            PaymentStatus::FAILED,
            PaymentStatus::EXPIRED,
        ],
        PaymentStatus::CAPTURED->value => [],
        PaymentStatus::FAILED->value => [],
        PaymentStatus::CANCELLED->value => [],
        PaymentStatus::EXPIRED->value => [],
    ];

    public function canTransition(PaymentStatus $from, PaymentStatus $to): bool
    {
        $allowed = self::ALLOWED_TRANSITIONS[$from->value] ?? [];

        return in_array($to, $allowed, true);
    }

    public function assertCanTransition(PaymentStatus $from, PaymentStatus $to): void
    {
        if (! $this->canTransition($from, $to)) {
            throw new InvalidPaymentTransitionException($from, $to);
        }
    }
}
