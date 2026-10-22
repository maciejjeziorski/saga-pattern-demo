<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Card = 'card';
    case Blik = 'blik';
    case BankTransfer = 'bank_transfer';
}
