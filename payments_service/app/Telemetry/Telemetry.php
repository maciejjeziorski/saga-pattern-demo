<?php

namespace App\Telemetry;

use Monolog\Handler\HandlerInterface;
use Monolog\Handler\NoopHandler;
use Monolog\Level;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Logs\LoggerProviderInterface;
use OpenTelemetry\API\Trace\NoopTracerProvider;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Contrib\Logs\Monolog\Handler;
use OpenTelemetry\Contrib\Logs\Monolog\HandlerConfiguration;
use OpenTelemetry\Contrib\Otlp\LogsExporter;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\BatchLogRecordProcessor;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Throwable;

/**
 * Sends traces and logs to the OpenTelemetry Collector named by OTEL_EXPORTER_OTLP_ENDPOINT.
 * Without that variable (as in the tests) every call does nothing.
 *
 * OTEL_SERVICE_NAME names the service. This file must be identical in all three services.
 */
final class Telemetry
{
    private const EXPORT_TIMEOUT_SECONDS = 1.0;

    private const FLUSH_INTERVAL_SECONDS = 1.0;

    private static bool $booted = false;

    private static ?TracerProviderInterface $tracers = null;

    private static ?LoggerProviderInterface $logs = null;

    private static float $flushedAt = 0.0;

    /**
     * Starts a span. The caller activates it, and ends it.
     *
     * @param  SpanKind::KIND_*  $kind
     * @param  array<string, mixed>  $attributes
     * @param  string|null  $traceparent  W3C trace context of a parent in another process
     */
    public static function start(
        string $name,
        int $kind = SpanKind::KIND_INTERNAL,
        array $attributes = [],
        ?string $traceparent = null,
    ): SpanInterface {
        self::boot();

        $builder = (self::$tracers ?? new NoopTracerProvider())->getTracer('saga')->spanBuilder($name)
            ->setSpanKind($kind)
            ->setAttributes($attributes);

        if ($traceparent !== null) {
            $builder->setParent(TraceContextPropagator::getInstance()->extract(['traceparent' => $traceparent]));
        }

        return $builder->startSpan();
    }

    /**
     * Runs the work inside a span, recording an exception that escapes it.
     *
     * @template T
     *
     * @param  SpanKind::KIND_*  $kind
     * @param  array<string, mixed>  $attributes
     * @param  callable(SpanInterface): T  $work
     * @return T
     */
    public static function trace(
        string $name,
        int $kind,
        array $attributes,
        callable $work,
        ?string $traceparent = null,
    ): mixed {
        $span = self::start($name, $kind, $attributes, $traceparent);
        $scope = $span->activate();

        try {
            return $work($span);
        } catch (Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());

            throw $e;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    /** The W3C trace context of the active span, to hand to another process. */
    public static function traceparent(): ?string
    {
        $carrier = [];
        TraceContextPropagator::getInstance()->inject($carrier);

        return $carrier['traceparent'] ?? null;
    }

    /** A Monolog handler that exports log records, linked to the active span. */
    public static function logHandler(): HandlerInterface
    {
        self::boot();

        return self::$logs === null
            ? new NoopHandler()
            : new Handler(self::$logs, Level::Info, config: new HandlerConfiguration(Handler::MODE_OTEL));
    }

    /** For long-running processes: call often; it exports at most once a second. */
    public static function flushIfDue(): void
    {
        if (microtime(true) - self::$flushedAt >= self::FLUSH_INTERVAL_SECONDS) {
            self::flush();
        }
    }

    public static function flush(): void
    {
        self::$flushedAt = microtime(true);

        if (self::$tracers instanceof TracerProvider) {
            self::$tracers->forceFlush();
        }

        if (self::$logs instanceof LoggerProvider) {
            self::$logs->forceFlush();
        }
    }

    private static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;
        $endpoint = rtrim((string) getenv('OTEL_EXPORTER_OTLP_ENDPOINT'), '/');

        if ($endpoint === '') {
            return;
        }

        // A wrong telemetry setting must not stop the application.
        try {
            $resource = ResourceInfoFactory::defaultResource();

            self::$tracers = TracerProvider::builder()
                ->setResource($resource)
                ->addSpanProcessor(
                    new BatchSpanProcessor(
                        new SpanExporter(self::transport("{$endpoint}/v1/traces")),
                        Clock::getDefault(),
                    ),
                )
                ->build();

            self::$logs = LoggerProvider::builder()
                ->setResource($resource)
                ->addLogRecordProcessor(
                    new BatchLogRecordProcessor(
                        new LogsExporter(self::transport("{$endpoint}/v1/logs")),
                        Clock::getDefault(),
                    ),
                )
                ->build();
        } catch (Throwable $e) {
            error_log("Telemetry is disabled: {$e->getMessage()}");

            return;
        }

        register_shutdown_function(self::flush(...));
    }

    /** A short timeout and no retries: telemetry must never hold up the application. */
    private static function transport(string $url): TransportInterface
    {
        return (new OtlpHttpTransportFactory())->create(
            $url,
            'application/x-protobuf',
            timeout: self::EXPORT_TIMEOUT_SECONDS,
            maxRetries: 0,
        );
    }
}
