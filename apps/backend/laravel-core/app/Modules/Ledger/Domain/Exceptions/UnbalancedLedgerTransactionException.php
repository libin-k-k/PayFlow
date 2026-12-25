<?php

namespace App\Modules\Ledger\Domain\Exceptions;

use DomainException;

final class UnbalancedLedgerTransactionException extends DomainException
{
    public function __construct(int $debitsMinor, int $creditsMinor)
    {
        parent::__construct(sprintf(
            'Ledger transaction is unbalanced: debits (%d) != credits (%d).',
            $debitsMinor,
            $creditsMinor,
        ));
    }
}
