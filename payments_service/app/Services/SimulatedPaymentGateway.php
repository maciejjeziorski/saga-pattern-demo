<?php

namespace App\Services;

use App\Enums\PaymentMethod;

final class SimulatedPaymentGateway implements PaymentGateway
{
    public function __construct(private readonly int $successRate)
    {
    }

    public function charge(int $amountCents, PaymentMethod $method): ?string
    {
        return random_int(1, 100) <= $this->successRate ? null : 'Declined by the payment gateway (simulated).';
    }
}
