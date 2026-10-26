<?php

namespace App\Reservation;

enum ReservationStatus: string
{
    case Confirmed = 'CONFIRMED';
    case Failed = 'FAILED';
    case Canceled = 'CANCELED';
    case Shipped = 'SHIPPED';
}
