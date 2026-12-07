<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Subscription\SubscriptionPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Subscription\SchoolSubscriptionController;
use App\Http\Middleware\IdentifyTenant;

Route::post('/subscribe', [SchoolSubscriptionController::class, 'subscribe'])
    ->name('school-subscriptions.store');

Route::middleware(['auth:sanctum', IdentifyTenant::class])->group(function () {
    Route::post('/upgrade', [SchoolSubscriptionController::class, 'upgradePlan'])->name('upgrade.subscription.plan')->middleware(AdminCan::of(SubscriptionPermissions::MANAGE));
    Route::post('/renew', [SchoolSubscriptionController::class, 'renewPlan'])->name('renew.subscription.plan')->middleware(AdminCan::of(SubscriptionPermissions::MANAGE));
    Route::get('/', [SchoolSubscriptionController::class, 'getSchoolSubscriptions'])->name('get.school.branch.subscriptions')->middleware(AdminCan::of(SubscriptionPermissions::VIEW));
    Route::get('/recommended-plan', [SchoolSubscriptionController::class, 'recommendPlan'])->name("recommended.plan")->middleware(AdminCan::of(SubscriptionPermissions::VIEW));
    Route::get('/plan-insights', [SchoolSubscriptionController::class, 'getPlanInsights'])->name('subscription.plan.insights')->middleware(AdminCan::of(SubscriptionPermissions::VIEW));

});
