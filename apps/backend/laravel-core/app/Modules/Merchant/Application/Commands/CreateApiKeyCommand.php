<?php

namespace App\Modules\Merchant\Application\Commands;

final readonly class CreateApiKeyCommand
{
    public function __construct(
        public string $merchantId,
        public string $name,
        public string $mode,
    ) {}
}
