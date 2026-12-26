<?php

namespace App\AnalyticsEngine\Http;

use App\Services\ApiResponseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admits only services configured in analytics.ingest.sources. The signature
 * covers the time and the exact body, so a request cannot be altered, nor
 * replayed after the tolerance; within it, repeated event ids are ignored.
 *
 *   X-Analytics-Source      the source name
 *   X-Analytics-Timestamp   Unix time in seconds
 *   X-Analytics-Signature   hex HMAC-SHA256 of "{timestamp}.{body}" with the source's secret
 */
class VerifyIngestSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (strlen($request->getContent()) > config('analytics.ingest.max_bytes')) {
            return ApiResponseService::error('The request is too large.', null, 413);
        }

        $source = (string) $request->header('X-Analytics-Source');
        $timestamp = (string) $request->header('X-Analytics-Timestamp');
        // Looked up as an array key: a name with dots must not walk into other settings.
        $settings = config('analytics.ingest.sources')[$source] ?? null;
        $secret = (string) ($settings['secret'] ?? '');

        if ($secret === ''
            || ! ctype_digit($timestamp)
            || abs(time() - (int) $timestamp) > config('analytics.ingest.signature_tolerance')
            || ! hash_equals(hash_hmac('sha256', "{$timestamp}.{$request->getContent()}", $secret), strtolower((string) $request->header('X-Analytics-Signature')))) {
            // One answer for every reason: it must not help guessing.
            return ApiResponseService::error('Invalid analytics signature.', null, 401);
        }
        $request->attributes->set('analytics.source', $source);

        return $next($request);
    }
}
