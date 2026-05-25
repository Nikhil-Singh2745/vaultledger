<?php

namespace App\Domain\Ledger\Enums;

enum EntryType: string
{
    case Debit = 'debit';
    case Credit = 'credit';
}
