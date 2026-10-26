<?php

namespace App\Reservation;

use InvalidArgumentException;

/** The products of one order, with repeated lines added together. */
final readonly class ReservationItems
{
    /** @param array<string, int> $quantities quantity keyed by product name */
    private function __construct(public array $quantities)
    {
    }

    /** @param mixed $products the "products" list of an OrderCreated event */
    public static function fromEventData(mixed $products): self
    {
        if (!is_array($products) || $products === []) {
            throw new InvalidArgumentException('The order has no products.');
        }

        $quantities = [];

        foreach ($products as $line) {
            $name = mb_strtolower(trim((string) ($line['product'] ?? '')));
            $count = $line['count'] ?? null;

            if ($name === '' || !is_int($count) || $count < 1) {
                throw new InvalidArgumentException('The order has an invalid product line.');
            }

            $quantities[$name] = ($quantities[$name] ?? 0) + $count;
        }

        // A stable order of row locks prevents deadlocks between workers.
        ksort($quantities, SORT_STRING);

        return new self($quantities);
    }
}
