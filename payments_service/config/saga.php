<?php

return [
    'service' => 'payments_service',
    'rabbitmq_url' => env('RABBITMQ_URL', 'amqp://guest:guest@127.0.0.1:5672/%2f'),
    // Base of the payment link that is handed to the customer.
    'public_url' => env('PAYMENTS_PUBLIC_URL', 'http://localhost:8003'),
    // Orders above this amount get PaymentFailed.
    'max_amount' => (float) env('PAYMENT_MAX_AMOUNT', 10000),
    // Chance, in percent, that the simulated gateway accepts a payment.
    'success_rate' => (int) env('PAYMENT_SUCCESS_RATE', 95),
];
