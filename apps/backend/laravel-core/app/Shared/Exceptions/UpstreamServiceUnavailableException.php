<?php

namespace App\Shared\Exceptions;

use RuntimeException;

/**
 * Raised when an internal Go service cannot be reached or does not accept
 * the signed request. The message is for logs only and is never returned to clients.
 */
final class UpstreamServiceUnavailableException extends RuntimeException {}
