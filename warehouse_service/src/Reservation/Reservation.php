<?php

namespace App\Reservation;

final readonly class Reservation
{
    /** @param array<string, int> $quantities */
    public function __construct(
        public string $orderId,
        public ReservationStatus $status,
        public array $quantities,
    ) {
    }
}
