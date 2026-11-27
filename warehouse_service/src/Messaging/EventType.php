<?php

namespace App\Messaging;

/** Names of all events in the system. The name is also the RabbitMQ routing key. */
final class EventType
{
    public const ORDER_CREATED = 'OrderCreated';

    public const ORDER_PENDING = 'OrderPending';

    public const ORDER_FAILED = 'OrderFailed';

    /** The order was paid and its products shipped: the saga ended successfully. */
    public const ORDER_COMPLETED = 'OrderCompleted';

    public const PRODUCTS_RESERVATION_CONFIRMED = 'ProductsReservationConfirmed';

    public const PRODUCTS_RESERVATION_FAILED = 'ProductsReservationFailed';

    public const PRODUCTS_RESERVATION_CANCELED = 'ProductsReservationCanceled';

    public const PRODUCTS_RESERVATION_SHIPPED = 'ProductsReservationShipped';

    /** The goods were reserved and paid for, but cannot be handed over. */
    public const PRODUCTS_RESERVATION_UNAVAILABLE = 'ProductsReservationUnavailable';

    public const PAYMENT_CREATED = 'PaymentCreated';

    public const PAYMENT_FAILED = 'PaymentFailed';

    public const PAYMENT_CANCELED = 'PaymentCanceled';

    public const PAYMENT_ACCEPTED = 'PaymentAccepted';

    public const PAYMENT_REJECTED = 'PaymentRejected';

    /** The money of a paid order that failed was returned. */
    public const PAYMENT_REFUNDED = 'PaymentRefunded';
}
