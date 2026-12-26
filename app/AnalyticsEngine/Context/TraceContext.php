<?php

namespace App\AnalyticsEngine\Context;

use Illuminate\Http\Request;
use Throwable;

/**
 * Finds the current trace id. It never starts a trace: tracing belongs to
 * OpenTelemetry or Sentry, analytics only records which trace it was part of.
 */
class TraceContext
{
    public function current(?Request $request = null): ?string
    {
        return $this->fromOpenTelemetry()
            ?? $this->fromTraceParent($request?->headers->get('traceparent'))
            ?? $this->fromSentry();
    }

    /** The trace id of a W3C "traceparent" header. */
    public function fromTraceParent(?string $header): ?string
    {
        if ($header === null || ! preg_match('/^[\da-f]{2}-([\da-f]{32})-[\da-f]{16}-[\da-f]{2}/', strtolower(trim($header)), $match)) {
            return null;
        }

        return $match[1] === str_repeat('0', 32) ? null : $match[1];
    }

    /** Used once the OpenTelemetry SDK is installed; the package is not a dependency today. */
    private function fromOpenTelemetry(): ?string
    {
        $span = 'OpenTelemetry\API\Trace\Span';
        if (! class_exists($span)) {
            return null;
        }
        try {
            $context = $span::getCurrent()->getContext();

            return $context->isValid() ? $context->getTraceId() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function fromSentry(): ?string
    {
        // Without a DSN Sentry traces nothing, and its id would lead nowhere.
        if (! config('sentry.dsn') || ! function_exists('Sentry\getTraceparent')) {
            return null;
        }
        try {
            // "{trace id}-{span id}[-{sampled}]"
            $id = strstr(\Sentry\getTraceparent(), '-', true);

            return $id && strlen($id) === 32 ? $id : null;
        } catch (Throwable) {
            return null;
        }
    }
}
