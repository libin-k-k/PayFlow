<?php

namespace App\Modules\Orders\Application\Commands;

final readonly class CreateOrderCommand
{
    public function __construct(
        public string $merchantId,
        public string $merchantOrderId,
        public int $amountMinor,
        public string $currency,
        public ?string $customerEmail,
        public ?string $description,
    ) {}
}
