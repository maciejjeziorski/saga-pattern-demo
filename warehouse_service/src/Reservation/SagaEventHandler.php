<?php

namespace App\Reservation;

use App\Infrastructure\ProcessedEvents;
use App\Messaging\EventEnvelope;
use App\Messaging\EventHandler;
use App\Messaging\EventType;
use App\Messaging\Outbox;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

final class SagaEventHandler implements EventHandler
{
    private const PRODUCER = 'warehouse_service';

    public function __construct(
        private readonly Connection $db,
        private readonly ProcessedEvents $processed,
        private readonly ReservationRepository $reservations,
        private readonly StockRepository $stock,
        private readonly Outbox $outbox,
        private readonly LoggerInterface $logger,
        /** Chance, in percent, that paid-for goods turn out to be unavailable (PRODUCT_UNAVAILABLE_RATE). */
        #[Autowire(env: 'int:PRODUCT_UNAVAILABLE_RATE')]
        private readonly int $unavailableRate,
    ) {
    }

    public function handle(EventEnvelope $event): void
    {
        $this->db->transactional(function () use ($event): void {
            if (!$this->processed->claim($event->eventId)) {
                $this->logger->info('Duplicate event ignored', $event->logContext());

                return;
            }

            match ($event->eventType) {
                EventType::ORDER_CREATED => $this->reserve($event),
                EventType::ORDER_FAILED => $this->cancel($event),
                // Not PaymentAccepted: only the orders service knows whether the order timed out first.
                EventType::ORDER_PAID => $this->ship($event),
                // The products have left already: nothing more to do.
                EventType::ORDER_COMPLETED => $this->logger->info('Noted OrderCompleted', $event->logContext()),
                default => $this->logger->warning('Unexpected event', $event->logContext()),
            };
        });
    }

    public function giveUp(EventEnvelope $event, Throwable $reason): void
    {
        $this->logger->critical('Warehouse event could not be processed', $event->logContext());

        if ($event->eventType !== EventType::ORDER_CREATED) {
            return;
        }

        // Tell the orders service, so the order does not stay in CREATED.
        $this->db->transactional(function () use ($event): void {
            if ($this->reservations->find($event->orderId) === null) {
                $this->recordFailure($event, 'The products could not be reserved.');
            }
        });
    }

    private function reserve(EventEnvelope $event): void
    {
        // Also covers an OrderFailed that overtook this event.
        if ($this->reservations->find($event->orderId) !== null) {
            $this->logger->info('A reservation record already exists', $event->logContext());

            return;
        }

        try {
            $items = ReservationItems::fromEventData($event->data['products'] ?? null);
        } catch (InvalidArgumentException $e) {
            $this->recordFailure($event, $e->getMessage());

            return;
        }

        $failure = $this->stock->reserve($items);

        if ($failure !== null) {
            $this->recordFailure($event, $failure);

            return;
        }

        $this->reservations->add($event->orderId, ReservationStatus::Confirmed, $items->quantities);
        $this->emit(EventType::RESERVATION_CONFIRMED, $event->orderId, ['products' => $items->quantities]);
        $this->logger->info('Products reserved', $event->logContext());
    }

    private function cancel(EventEnvelope $event): void
    {
        $reservation = $this->reservations->find($event->orderId);

        if ($reservation === null) {
            // Remember the cancellation, in case OrderCreated is still waiting for a retry.
            $this->reservations->add($event->orderId, ReservationStatus::Canceled);

            return;
        }

        if ($reservation->status === ReservationStatus::Shipped) {
            $this->logger->critical('OrderFailed for shipped products', $event->logContext());

            return;
        }

        if ($reservation->status === ReservationStatus::Confirmed) {
            $this->stock->release($reservation->quantities);
            $this->reservations->changeStatus($event->orderId, ReservationStatus::Canceled);
            $this->emit(
                EventType::RESERVATION_CANCELED,
                $event->orderId,
                ['products' => $reservation->quantities],
            );
            $this->logger->info('Reservation canceled, stock released', $event->logContext());
        }
    }

    private function ship(EventEnvelope $event): void
    {
        $reservation = $this->reservations->find($event->orderId)
            ?? throw new RuntimeException('No reservation exists for this order yet.');

        if ($reservation->status !== ReservationStatus::Confirmed) {
            $this->logger->warning(
                "Cannot ship a reservation in status {$reservation->status->value}",
                $event->logContext(),
            );

            return;
        }

        if (random_int(1, 100) <= $this->unavailableRate) {
            $this->stock->writeOff($reservation->quantities);
            $this->reservations->changeStatus($event->orderId, ReservationStatus::Unavailable);
            $this->emit(EventType::RESERVATION_UNAVAILABLE, $event->orderId, [
                'products' => $reservation->quantities,
                'reason' => 'The products are lost or broken and cannot be shipped.',
            ]);
            $this->logger->warning('Reserved products are unavailable', $event->logContext());

            return;
        }

        $this->stock->ship($reservation->quantities);
        $this->reservations->changeStatus($event->orderId, ReservationStatus::Shipped);
        $this->emit(EventType::RESERVATION_SHIPPED, $event->orderId, ['products' => $reservation->quantities]);
        $this->logger->info('Reservation ready for dispatch', $event->logContext());
    }

    private function recordFailure(EventEnvelope $event, string $reason): void
    {
        $this->reservations->add($event->orderId, ReservationStatus::Failed, failureReason: mb_substr($reason, 0, 255));
        $this->emit(EventType::RESERVATION_FAILED, $event->orderId, ['reason' => $reason]);
        $this->logger->warning('Reservation failed', $event->logContext() + ['reason' => $reason]);
    }

    /** @param array<string, mixed> $data */
    private function emit(string $type, string $orderId, array $data): void
    {
        $this->outbox->add(EventEnvelope::create($type, $orderId, self::PRODUCER, $data));
    }
}
