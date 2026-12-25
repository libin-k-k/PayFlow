<?php

namespace App\Modules\Payments\Application\DTOs;

final readonly class CreatePaymentResult
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public int $httpStatus,
        public bool $replayed,
    ) {}
}
