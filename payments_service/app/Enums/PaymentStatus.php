<?php

namespace App\Enums;

enum PaymentStatus: string
{
    /** Exists, but the order is not confirmed yet. */
    case Created = 'CREATED';
    /** The order is PENDING: the customer may pay. */
    case Pending = 'PENDING';
    case Paid = 'PAID';
    /** Paid, then the order failed and the money was returned. */
    case Refunded = 'REFUNDED';
    case Canceled = 'CANCELED';
    case Failed = 'FAILED';
}
