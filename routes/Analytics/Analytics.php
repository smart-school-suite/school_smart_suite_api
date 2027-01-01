<?php

use App\AnalyticsEngine\Enums\Report;
use App\AnalyticsEngine\Http\VerifyIngestSignature;
use App\Http\Controllers\Analytics\AnalyticsIngestController;
use App\Http\Controllers\Analytics\AnalyticsReportController;
use Illuminate\Support\Facades\Route;

// Platform, usage and performance analytics (docs/analytics-api.md). Not the
// school's own statistics: those are under academic-stats, financial-stats...
Route::middleware(['throttle:analytics-ingest', VerifyIngestSignature::class])
    ->post('ingest', AnalyticsIngestController::class)->name('analytics.ingest');

// Without IdentifyTenant: app admins belong to no branch. AnalyticsAuthorizer checks every read.
Route::middleware(['auth:sanctum', 'throttle:analytics-read'])
    ->whereIn('report', array_column(Report::cases(), 'value'))
    ->group(function () {
        Route::get('ably-token', [AnalyticsReportController::class, 'ablyToken'])->name('analytics.ably-token');
        Route::get('health', [AnalyticsReportController::class, 'health'])->name('analytics.health');
        Route::get('platform/{report}', [AnalyticsReportController::class, 'platform'])->name('analytics.platform');
        Route::get('tenant/{report}', [AnalyticsReportController::class, 'ownTenant'])->name('analytics.tenant');
        Route::get('branch/{report}', [AnalyticsReportController::class, 'ownBranch'])->name('analytics.branch');
        Route::get('tenants/{schoolId}/{report}', [AnalyticsReportController::class, 'tenant'])->name('analytics.tenants');
        Route::get('branches/{schoolBranchId}/{report}', [AnalyticsReportController::class, 'branch'])->name('analytics.branches');
    });
