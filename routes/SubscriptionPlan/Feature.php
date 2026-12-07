<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SubscriptionPlan\FeatureController;

Route::post('/create', [FeatureController::class, 'createFeature'])->name('create.feature')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::put('/update', [FeatureController::class, 'updateFeature'])->name('update.feature')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete('/{featureId}/delete', [FeatureController::class, 'deleteFeature'])->name('delete.feature')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/', [FeatureController::class, 'getFeatures'])->name('get.features')->middleware(AdminCan::anyone());
Route::get('/{featureId}/activate', [FeatureController::class, 'activateFeature'])->name('activate.feature')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/{featureId}/deactivate', [FeatureController::class, 'deactivateFeature'])->name('deactivate.feature')->middleware(['auth:sanctum', AdminCan::platform()]);
