<?php

namespace App\Data;

use App\Support\Money;

final readonly class ProductLine
{
    public function __construct(
        public string $product,
        public int $count,
        public int $unitPriceCents,
    ) {
    }

    /** @return array{product: string, count: int, unit_price: float} */
    public function toArray(): array
    {
        return [
            'product' => $this->product,
            'count' => $this->count,
            'unit_price' => Money::fromCents($this->unitPriceCents),
        ];
    }
}
