<?php

namespace App\Exceptions;

use App\Enums\PaymentStatus;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class PaymentNotPayable extends RuntimeException
{
    public function __construct(private readonly PaymentStatus $status)
    {
        parent::__construct(match ($status) {
            PaymentStatus::Created => 'The order is not confirmed yet. Try again shortly.',
            PaymentStatus::Paid => 'This payment has already been made.',
            default => 'This payment can no longer be made.',
        });
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'status' => $this->status->value], 409);
    }

}
