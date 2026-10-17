<?php

namespace App\Enums;

enum OrderStatus: string
{
    /** Waiting for both the stock reservation and the payment record. */
    case Created = 'CREATED';
    /** Reserved and payable. */
    case Pending = 'PENDING';
    case Failed = 'FAILED';
    case Paid = 'PAID';
}
