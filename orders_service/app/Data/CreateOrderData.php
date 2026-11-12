<?php

namespace App\Data;

final readonly class CreateOrderData
{
    /** @param list<ProductLine> $products */
    public function __construct(
        public string $customerName,
        public string $customerEmail,
        public array $products,
        public int $deliveryPriceCents,
        public int $totalPriceCents,
    ) {
    }
}
