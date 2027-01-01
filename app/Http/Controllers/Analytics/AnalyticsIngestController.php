<?php

namespace App\Http\Controllers\Analytics;

use App\AnalyticsEngine\Buffer\AppendStatus;
use App\AnalyticsEngine\Buffer\EventIngestor;
use App\AnalyticsEngine\Context\TenantDirectory;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Events\EventFactory;
use App\AnalyticsEngine\Events\InvalidAnalyticsEvent;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\Http\Controllers\Controller;
use App\Services\ApiResponseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Events from other SSS services, such as the timetable scheduler (docs/analytics-api.md). */
class AnalyticsIngestController extends Controller
{
    public function __invoke(Request $request, EventFactory $factory, EventIngestor $ingestor, TenantDirectory $tenants, CircuitBreaker $breaker): JsonResponse
    {
        if (! config('analytics.enabled')) {
            return ApiResponseService::error('Analytics are switched off.', null, 503);
        }
        $events = json_decode($request->getContent(), true)['events'] ?? null;
        if (! is_array($events) || ! array_is_list($events) || $events === []) {
            return ApiResponseService::error('The field [events] must be a non-empty list.', null, 422);
        }
        if (count($events) > config('analytics.ingest.max_events')) {
            return ApiResponseService::error('Too many events: send at most ' . config('analytics.ingest.max_events') . ' at once.', null, 422);
        }

        $source = (string) $request->attributes->get('analytics.source');
        $results = $accepted = [];
        try {
            foreach ($events as $index => $data) {
                try {
                    $accepted[$index] = $this->read($data, $source, $factory, $tenants);
                } catch (InvalidAnalyticsEvent $e) {
                    $results[$index] = ['status' => 'rejected', 'reason' => $e->getMessage()];
                }
            }
            if ($accepted !== [] && $breaker->open()) {
                return $this->retryLater();
            }
            foreach ($ingestor->ingest($accepted) as $index => $status) {
                $results[$index] = ['status' => match ($status) {
                    AppendStatus::Stored => 'accepted',
                    AppendStatus::Duplicate => 'duplicate',
                    AppendStatus::Shed, AppendStatus::Refused => 'overloaded',
                }];
            }
        } catch (Throwable $e) {
            $breaker->trip();
            Log::warning('Ingested analytics events could not be buffered.', ['source' => $source, 'events' => count($accepted), 'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);

            return $this->retryLater();
        }

        ksort($results);
        $counts = array_count_values(array_column($results, 'status'));
        $list = [];
        foreach ($results as $index => $result) {
            $list[] = ['index' => $index, 'event_id' => is_array($events[$index]) && is_string($events[$index]['event_id'] ?? null) ? mb_substr($events[$index]['event_id'], 0, 64) : null] + $result;
        }

        return ApiResponseService::success('Events processed', [
            'accepted' => $counts['accepted'] ?? 0, 'duplicates' => $counts['duplicate'] ?? 0,
            'rejected' => $counts['rejected'] ?? 0, 'overloaded' => $counts['overloaded'] ?? 0,
            'results' => $list,
        ], null, 202);
    }

    private function read(mixed $data, string $source, EventFactory $factory, TenantDirectory $tenants): AnalyticsEvent
    {
        if (! is_array($data)) {
            throw new InvalidAnalyticsEvent('An event must be an object.');
        }
        $name = $data['event_name'] ?? null;
        $prefixes = config('analytics.ingest.sources')[$source]['events'] ?? [];
        if (! is_string($name) || array_filter($prefixes, static fn ($prefix) => str_starts_with($name, $prefix)) === []) {
            throw new InvalidAnalyticsEvent('This source may not send this event.');
        }

        $branch = $data['school_branch_id'] ?? null;
        $tenant = null;
        if ($branch !== null) {
            // The university is looked up, not believed: a tenant_id in the event is ignored.
            $tenant = is_string($branch) && $branch !== '' ? $tenants->tenantOf($branch) : null;
            if ($tenant === null) {
                throw new InvalidAnalyticsEvent('The field [school_branch_id] is not a known branch.');
            }
        }

        return $factory->fromExternal($data, $source, $tenant, $branch);
    }

    private function retryLater(): JsonResponse
    {
        return ApiResponseService::error('Events cannot be stored at the moment. Send them again with the same event ids.', null, 503)
            ->header('Retry-After', (string) max(5, (int) config('analytics.redis.circuit_seconds')));
    }
}
