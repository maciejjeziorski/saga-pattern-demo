<?php

namespace App\Reservation;

enum ReservationStatus: string
{
    case Confirmed = 'CONFIRMED';
    case Failed = 'FAILED';
    case Canceled = 'CANCELED';
    case Shipped = 'SHIPPED';
    /** Paid for, but the goods turned out to be lost or broken. */
    case Unavailable = 'UNAVAILABLE';
}
