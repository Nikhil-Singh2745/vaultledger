<?php

namespace App\Exceptions;

use RuntimeException;

class UnbalancedTransactionException extends RuntimeException
{
    public function __construct(int $debits, int $credits, string $currency)
    {
        parent::__construct(
            "Ledger transaction is unbalanced for {$currency}: debits={$debits}, credits={$credits}."
        );
    }
}
