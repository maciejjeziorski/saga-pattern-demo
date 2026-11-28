<?php

// Lets the browser page of web_service call this API from its own origin.
return [
    'paths' => ['payments', 'payments/*'],
    'allowed_methods' => ['GET', 'POST'],
    'allowed_origins' => explode(',', env('WEB_SERVICE_ORIGINS', 'http://localhost:8000,http://127.0.0.1:8000')),
    'allowed_headers' => ['Accept', 'Content-Type'],
];
