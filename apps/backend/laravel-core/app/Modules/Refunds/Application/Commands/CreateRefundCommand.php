<?php

namespace App\Modules\Refunds\Application\Commands;

final readonly class CreateRefundCommand
{
    public function __construct(
        public string $merchantId,
        public string $paymentId,
        public int $amountMinor,
        public ?string $reason = null,
    ) {}
}
