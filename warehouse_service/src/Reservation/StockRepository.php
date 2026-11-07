<?php

namespace App\Reservation;

use Doctrine\DBAL\Connection;

/** `available` can still be ordered; `reserved` is held for orders not yet shipped. */
final class StockRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * All or nothing: stock changes only when every product can be reserved.
     * Must run inside a transaction.
     *
     * @return string|null why the reservation is impossible, or null on success
     */
    public function reserve(ReservationItems $items): ?string
    {
        // Rows are always locked in the same order, so concurrent reservations cannot deadlock.
        $quantities = $items->quantities;
        ksort($quantities);

        foreach ($quantities as $product => $quantity) {
            $available = $this->db->fetchOne('SELECT available FROM stock WHERE product = ? FOR UPDATE', [$product]);

            if ($available === false) {
                return "Unknown product \"{$product}\".";
            }

            if ($available < $quantity) {
                return "Not enough \"{$product}\" in stock: {$available} available, {$quantity} requested.";
            }
        }

        foreach ($quantities as $product => $quantity) {
            $this->move($product, available: -$quantity, reserved: $quantity);
        }

        return null;
    }

    /** @param array<string, int> $quantities */
    public function release(array $quantities): void
    {
        ksort($quantities);

        foreach ($quantities as $product => $quantity) {
            $this->move((string) $product, available: $quantity, reserved: -$quantity);
        }
    }

    /** @param array<string, int> $quantities */
    public function ship(array $quantities): void
    {
        ksort($quantities);

        foreach ($quantities as $product => $quantity) {
            $this->move((string) $product, available: 0, reserved: -$quantity);
        }
    }

    /**
     * The reserved goods are lost or broken: they leave the stock and are not available again.
     *
     * @param array<string, int> $quantities
     */
    public function writeOff(array $quantities): void
    {
        $this->ship($quantities);
    }

    private function move(string $product, int $available, int $reserved): void
    {
        $this->db->executeStatement(
            'UPDATE stock SET available = available + ?, reserved = reserved + ? WHERE product = ?',
            [$available, $reserved, $product],
        );
    }
}
