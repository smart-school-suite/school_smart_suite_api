<?php

namespace App\Http\Controllers\Analytics;

use App\AnalyticsEngine\Enums\Report;
use App\AnalyticsEngine\Monitoring\HealthReport;
use App\AnalyticsEngine\Query\AnalyticsAuthorizer;
use App\AnalyticsEngine\Query\AnalyticsQueryService;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Query\InvalidQuery;
use App\AnalyticsEngine\Query\ReportUnavailable;
use App\AnalyticsEngine\Query\TimeRange;
use App\Http\Controllers\Controller;
use App\Services\Ably\AblyService;
use App\Services\ApiResponseService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/** Reads of the analytics engine (docs/analytics-api.md). Access is decided in AnalyticsQueryService. */
class AnalyticsReportController extends Controller
{
    public function __construct(
        private readonly AnalyticsQueryService $analytics,
        private readonly AnalyticsAuthorizer $authorizer,
    ) {}

    public function platform(Request $request, string $report): JsonResponse
    {
        return $this->answer($request, $report, fn () => AnalyticsScope::platform());
    }

    /** The user's own university. */
    public function ownTenant(Request $request, string $report): JsonResponse
    {
        return $this->answer($request, $report, fn () => AnalyticsScope::tenant((string) $this->authorizer->ownTenant($request->user())));
    }

    /** The user's own branch. */
    public function ownBranch(Request $request, string $report): JsonResponse
    {
        return $this->answer($request, $report, fn () => AnalyticsScope::branch((string) $request->user()->school_branch_id));
    }

    public function tenant(Request $request, string $schoolId, string $report): JsonResponse
    {
        return $this->answer($request, $report, fn () => AnalyticsScope::tenant($schoolId));
    }

    public function branch(Request $request, string $schoolBranchId, string $report): JsonResponse
    {
        return $this->answer($request, $report, fn () => AnalyticsScope::branch($schoolBranchId));
    }

    /** The state of the engine itself. For those who may read the whole platform. */
    public function health(Request $request, HealthReport $health): JsonResponse
    {
        if (! $this->authorizer->allows($request->user(), AnalyticsScope::platform())) {
            return ApiResponseService::error('You may not view these analytics.', null, 403);
        }
        if (! config('analytics.enabled')) {
            return ApiResponseService::error('Analytics are switched off.', null, 503);
        }

        return ApiResponseService::success('Analytics health fetched successfully', $health->collect());
    }

    /** An Ably token for the analytics channels the user may follow. */
    public function ablyToken(Request $request, AblyService $ably): JsonResponse
    {
        if (! config('analytics.enabled') || ! config('analytics.publishing.enabled')) {
            return ApiResponseService::error('Live analytics are switched off.', null, 503);
        }
        if ($this->authorizer->liveScopes($request->user()) === []) {
            return ApiResponseService::error('You may not view these analytics.', null, 403);
        }
        try {
            return response()->json($ably->getAblyToken($request->user()));
        } catch (RuntimeException $e) {
            return ApiResponseService::error($e->getMessage(), null, 503);
        }
    }

    /** @param callable(): AnalyticsScope $scope */
    private function answer(Request $request, string $report, callable $scope): JsonResponse
    {
        $input = $request->validate([
            'period' => 'sometimes|string|max:10',
            'from' => 'sometimes|string|max:40',
            'to' => 'sometimes|string|max:40',
            'interval' => 'sometimes|string|max:20',
            'limit' => 'sometimes|integer|min:1|max:' . config('analytics.query.max_limit'),
        ]);
        if (! config('analytics.enabled')) {
            return ApiResponseService::error('Analytics are switched off.', null, 503);
        }

        try {
            $data = $this->analytics->run(
                $request->user(),
                Report::from($report),
                $scope(),
                TimeRange::parse($input['period'] ?? null, $input['from'] ?? null, $input['to'] ?? null, $input['interval'] ?? null),
                (int) ($input['limit'] ?? 20),
            );
        } catch (AuthorizationException $e) {
            return ApiResponseService::error($e->getMessage(), null, 403);
        } catch (InvalidQuery $e) {
            return ApiResponseService::error($e->getMessage(), null, 422);
        } catch (InvalidArgumentException) {
            // No such university or branch id, e.g. for a user without a branch.
            return ApiResponseService::error('You may not view these analytics.', null, 403);
        } catch (ReportUnavailable $e) {
            return ApiResponseService::error($e->getMessage(), null, 503);
        }
        $meta = $data['meta'];
        unset($data['meta']);

        return ApiResponseService::success('Analytics fetched successfully', $data, $meta);
    }
}
