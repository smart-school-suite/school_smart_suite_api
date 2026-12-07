<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SubscriptionPlan\PlanFeatureController;

Route::post('/assign', [PlanFeatureController::class, 'assignFeatureToPlan'])->name('assign.feature')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/remove', [PlanFeatureController::class, 'removeAssignedFeatures'])->name('remove.assigned.features')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/assignable/plan/{planId}', [PlanFeatureController::class, 'getAssignableFeatures'])->name('get.assignable.features')->middleware(AdminCan::anyone());
Route::get('/assigned/plan/{planId}', [PlanFeatureController::class, 'getAssignedFeatures'])->name('get.assigned.features')->middleware(AdminCan::anyone());

