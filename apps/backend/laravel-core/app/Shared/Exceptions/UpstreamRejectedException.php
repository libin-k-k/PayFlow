<?php

namespace App\Shared\Exceptions;

use RuntimeException;

/**
 * An internal Go service answered, but refused the operation. The HTTP status,
 * error code, and message are safe to pass through to the admin client.
 */
final class UpstreamRejectedException extends RuntimeException
{
    public function __construct(
        public readonly int $httpStatus,
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
