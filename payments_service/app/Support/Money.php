<?php

namespace App\Support;

/** Amounts are stored as integer cents and exposed as decimal numbers in JSON. */
final class Money
{
    public static function toCents(int|float|string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    public static function fromCents(int $cents): float
    {
        return $cents / 100;
    }
}
