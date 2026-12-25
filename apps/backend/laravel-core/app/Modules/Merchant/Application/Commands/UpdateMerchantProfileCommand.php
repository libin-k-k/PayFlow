<?php

namespace App\Modules\Merchant\Application\Commands;

final readonly class UpdateMerchantProfileCommand
{
    public function __construct(
        public string $merchantId,
        public string $businessName,
        public string $email,
    ) {}
}
