<?php

return [
    'service' => 'orders_service',
    'rabbitmq_url' => env('RABBITMQ_URL', 'amqp://guest:guest@127.0.0.1:5672/%2f'),
];
