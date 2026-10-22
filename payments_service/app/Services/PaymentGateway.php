<?php

namespace App\Services;

use App\Enums\PaymentMethod;

interface PaymentGateway
{
    /** @return string|null null when the charge succeeded, otherwise the reason for declining it */
    public function charge(int $amountCents, PaymentMethod $method): ?string;
}
