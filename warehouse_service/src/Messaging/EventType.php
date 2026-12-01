<?php

namespace App\Messaging;

/** Names of all events in the system. The name is also the RabbitMQ routing key. */
final class EventType
{
    public const ORDER_CREATED = 'OrderCreated';

    public const ORDER_PENDING = 'OrderPending';

    public const ORDER_FAILED = 'OrderFailed';

    /** The payment reached the order before it timed out: the products may be shipped. */
    public const ORDER_PAID = 'OrderPaid';

    /** The order was paid and its products shipped: the saga ended successfully. */
    public const ORDER_COMPLETED = 'OrderCompleted';

    public const RESERVATION_CONFIRMED = 'ReservationConfirmed';

    public const RESERVATION_FAILED = 'ReservationFailed';

    public const RESERVATION_CANCELED = 'ReservationCanceled';

    public const RESERVATION_SHIPPED = 'ReservationShipped';

    /** The goods were reserved and paid for, but cannot be handed over. */
    public const RESERVATION_UNAVAILABLE = 'ReservationUnavailable';

    public const PAYMENT_CREATED = 'PaymentCreated';

    public const PAYMENT_FAILED = 'PaymentFailed';

    public const PAYMENT_CANCELED = 'PaymentCanceled';

    public const PAYMENT_ACCEPTED = 'PaymentAccepted';

    public const PAYMENT_REJECTED = 'PaymentRejected';

    /** The money of a paid order that failed was returned. */
    public const PAYMENT_REFUNDED = 'PaymentRefunded';
}
