<?php

namespace App\Statistics;

use Illuminate\Support\Carbon;

/** The time window of the statistics, and the length of one step of its timeline. */
enum Period: string
{
    case Hour = '1h';
    case Day = '24h';
    case Week = '7d';
    case Month = '30d';
    case All = 'all';

    public function unit(): string
    {
        return match ($this) {
            self::Hour => 'minute',
            self::Day => 'hour',
            default => 'day',
        };
    }

    /** The start of the window, on a step boundary so that the first step is complete. Null for all time. */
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
