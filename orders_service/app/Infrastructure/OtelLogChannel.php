<?php

namespace App\Infrastructure;

use App\Telemetry\Telemetry;
use Monolog\Logger;

/** The "otel" log channel of config/logging.php. */
final class OtelLogChannel
{
    public function __invoke(): Logger
    {
        return new Logger('app', [Telemetry::logHandler()]);
    }
}
