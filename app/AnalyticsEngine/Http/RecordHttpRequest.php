<?php

namespace App\AnalyticsEngine\Http;

use App\AnalyticsEngine\AnalyticsManager;
use App\AnalyticsEngine\Recorders\DatabaseRecorder;
use Closure;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Measures every request. Before the response it only reads the clock; the
 * event is built in terminate(), when the client already has its answer.
 */
class RecordHttpRequest
{
    private const STARTED = 'analytics.started';
    private const DURATION = 'analytics.duration_ms';

    public function __construct(
        private readonly AnalyticsManager $analytics,
        private readonly DatabaseRecorder $database,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $request->attributes->set(self::STARTED, microtime(true));
        $response = $next($request);
        $request->attributes->set(self::DURATION, (hrtime(true) - $started) / 1e6);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $duration = $request->attributes->get(self::DURATION);
        if ($duration === null || $this->ignored($request)) {
            $this->database->discard();

            return;
        }

        $started = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $request->attributes->get(self::STARTED)));
        $this->analytics->recordHttpRequest(
            $request->method(),
            $this->route($request),
            $response->getStatusCode(),
            $duration,
            (int) $request->headers->get('Content-Length', '0'),
            $this->responseBytes($response),
            occurredAt: $started ?: null,
        );
        $this->database->report($this->analytics->origin());
    }

    /** The template of the matched route. The raw path is never used: it holds ids. */
    private function route(Request $request): string
    {
        $route = $request->route();

        return $route instanceof Route ? '/' . ltrim($route->uri(), '/') : '(unmatched)';
    }

    private function ignored(Request $request): bool
    {
        return $request->isMethod('OPTIONS')
            || in_array(ltrim($this->route($request), '/'), config('analytics.http.ignore_routes', []), true);
    }

    private function responseBytes(Response $response): int
    {
        if ($response->headers->has('Content-Length')) {
            return (int) $response->headers->get('Content-Length');
        }

        // Streams and downloads return false here; their size is unknown.
        return strlen((string) $response->getContent());
    }
}
