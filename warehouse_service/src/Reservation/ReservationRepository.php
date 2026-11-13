<?php

namespace App\Reservation;

use Doctrine\DBAL\Connection;

final class ReservationRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** Locks the row until the surrounding transaction ends. */
    public function find(string $orderId): ?Reservation
    {
        $row = $this->db->fetchAssociative(
            'SELECT status, items FROM reservations WHERE order_id = ? FOR UPDATE',
            [$orderId],
        );

        return $row === false ? null : new Reservation(
            $orderId,
            ReservationStatus::from($row['status']),
            json_decode($row['items'], true, 8, JSON_THROW_ON_ERROR),
        );
    }

    /** @param array<string, int> $quantities */
    public function add(
        string $orderId,
        ReservationStatus $status,
        array $quantities = [],
        ?string $failureReason = null,
    ): void {
        $this->db->insert('reservations', [
            'order_id' => $orderId,
            'status' => $status->value,
            'items' => json_encode((object) $quantities, JSON_THROW_ON_ERROR),
            'failure_reason' => $failureReason,
        ]);
    }

    public function changeStatus(string $orderId, ReservationStatus $status): void
    {
        $this->db->executeStatement(
            'UPDATE reservations SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE order_id = ?',
            [$status->value, $orderId],
        );
    }
}
