<?php

namespace App\Domain\Payment\Enums;

enum PaymentMethod: string
{
    case Card = 'card';
    case BankTransfer = 'bank_transfer';
    case Wallet = 'wallet';
}
