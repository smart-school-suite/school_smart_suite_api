<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Promotion\PromotionPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Promotion\PromotionRunController;


Route::get('/', [PromotionRunController::class, 'getPromotionRuns'])->name('get.promotionRuns')->middleware(AdminCan::of(PromotionPermissions::VIEW));
Route::post('/trigger', [PromotionRunController::class, 'triggerPromotionRun'])->name('trigger.triggerPromotionRun')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
Route::post('/bulk-trigger', [PromotionRunController::class, 'bulkTriggerPromotionRuns'])->name('bulk.triggerPromotionRuns')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
Route::post('/bulk-retry', [PromotionRunController::class, 'bulkRetryPromotionRuns'])->name('bulk.retryPromotionRuns')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
Route::post('/bulk-cancel', [PromotionRunController::class, 'bulkCancelPromotionRuns'])->name('bulk.cancelPromotionRuns')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
Route::get('/{runId}/log', [PromotionRunController::class, 'getPromotionRunLog'])->name('get.getPromotionRunLog')->middleware(AdminCan::of(PromotionPermissions::VIEW));
Route::post('/{runId}/retry', [PromotionRunController::class, 'retryPromotionRun'])->name('retry.retryPromotionRun')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
Route::get('/{runId}', [PromotionRunController::class, 'getPromotionRunById'])->name('get.getPromotionRunById')->middleware(AdminCan::of(PromotionPermissions::VIEW));
Route::post('/{runId}/cancel', [PromotionRunController::class, 'cancelPromotionRun'])->name('cancel.cancelPromotionRun')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
