<?php

namespace App\Http\Middleware;

use App\Telemetry\Telemetry;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Symfony\Component\HttpFoundation\Response;

/** Records every HTTP request, except health checks, as a span. */
final class TraceRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('up')) {
            return $next($request);
        }

        return Telemetry::trace(
            $request->method(),
            SpanKind::KIND_SERVER,
            ['http.request.method' => $request->method(), 'url.path' => $request->getPathInfo()],
            function (SpanInterface $span) use ($request, $next): Response {
                $response = $next($request);

                // The route is known only after routing; names with IDs would never group.
                $route = $request->route() === null ? 'unmatched' : '/' . ltrim($request->route()->uri(), '/');
                $span->updateName("{$request->method()} {$route}");
                $span->setAttribute('http.route', $route);
                $span->setAttribute('http.response.status_code', $response->getStatusCode());

                if ($response->getStatusCode() >= 500) {
                    $span->setStatus(StatusCode::STATUS_ERROR);
                }

                Log::info("{$request->method()} {$request->getPathInfo()} {$response->getStatusCode()}");

                return $response;
            },
            $request->header('traceparent'),
        );
    }
}
