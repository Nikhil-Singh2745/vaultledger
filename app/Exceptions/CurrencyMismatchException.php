<?php

namespace App\Exceptions;

use RuntimeException;

class CurrencyMismatchException extends RuntimeException
{
    public function __construct(string $expected, string $actual)
    {
        parent::__construct("Currency mismatch: expected {$expected}, got {$actual}.");
    }
}
