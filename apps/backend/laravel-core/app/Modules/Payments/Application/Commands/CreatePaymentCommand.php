<?php

namespace App\Modules\Payments\Application\Commands;

final readonly class CreatePaymentCommand
{
    public function __construct(
        public string $merchantId,
        public string $idempotencyKey,
        public string $orderId,
        public string $paymentMethod,
        public string $providerName,
    ) {}
}
