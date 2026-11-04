<?php

namespace App\Telemetry;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ScopeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Records every HTTP request, except health checks, as a span. */
final class TraceRequestsSubscriber implements EventSubscriberInterface
{
    private ?SpanInterface $span = null;
    private ?ScopeInterface $scope = null;

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['start', 256],
            KernelEvents::EXCEPTION => ['recordException', 0],
            KernelEvents::TERMINATE => ['finish', -256],
        ];
    }

    public function start(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || $request->getPathInfo() === '/up') {
            return;
        }

        $this->span = Telemetry::start(
            $request->getMethod(),
            SpanKind::KIND_SERVER,
            ['http.request.method' => $request->getMethod(), 'url.path' => $request->getPathInfo()],
            $request->headers->get('traceparent'),
        );
        $this->scope = $this->span->activate();
    }

    public function recordException(ExceptionEvent $event): void
    {
        $this->span?->recordException($event->getThrowable());
    }

    public function finish(TerminateEvent $event): void
    {
        if ($this->span === null) {
            return;
        }

        $request = $event->getRequest();
        $status = $event->getResponse()->getStatusCode();
        // Unmatched paths are grouped, so that span names stay few.
        $route = $request->attributes->has('_route') ? $request->getPathInfo() : 'unmatched';

        $this->span->updateName("{$request->getMethod()} {$route}");
        $this->span->setAttribute('http.route', $route);
        $this->span->setAttribute('http.response.status_code', $status);

        if ($status >= 500) {
            $this->span->setStatus(StatusCode::STATUS_ERROR);
        }

        $this->logger->info("{$request->getMethod()} {$request->getPathInfo()} {$status}");

        $this->scope?->detach();
        $this->span->end();
        $this->span = $this->scope = null;
    }
}
