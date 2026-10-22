<?php

namespace App\Enums;

enum PaymentStatus: string
{
    /** Exists, but the order is not confirmed yet. */
    case Created = 'CREATED';
    /** The order is PENDING: the customer may pay. */
    case Pending = 'PENDING';
    case Paid = 'PAID';
    case Canceled = 'CANCELED';
    case Failed = 'FAILED';
}
