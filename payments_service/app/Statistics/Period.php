<?php

namespace App\Statistics;

use Illuminate\Support\Carbon;

/** The time window of the statistics. The windows are those of orders_service. */
enum Period: string
{
    case Hour = '1h';
    case Day = '24h';
    case Week = '7d';
    case Month = '30d';
    case All = 'all';

    /** The start of the window. Null for all time. */
    public function start(): ?Carbon
    {
        $now = Carbon::now('UTC');

        return match ($this) {
            self::Hour => $now->startOfMinute()->subMinutes(59),
            self::Day => $now->startOfHour()->subHours(23),
            self::Week => $now->startOfDay()->subDays(6),
            self::Month => $now->startOfDay()->subDays(29),
            self::All => null,
        };
    }
}
