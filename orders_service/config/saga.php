<?php

return [
    'service' => 'orders_service',
    'rabbitmq_url' => env('RABBITMQ_URL', 'amqp://guest:guest@127.0.0.1:5672/%2f'),
    // Seconds the warehouse and payments have to confirm a new order; then it is cancelled.
    'creation_timeout' => (int) env('ORDER_CREATION_TIMEOUT', 30),
    // Seconds the customer has to pay a PENDING order; then it is cancelled.
    'payment_timeout' => (int) env('PAYMENT_TIMEOUT', 60),
];
