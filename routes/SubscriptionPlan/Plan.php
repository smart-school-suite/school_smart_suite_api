<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SubscriptionPlan\PlanController;
use App\Http\Middleware\IdentifyTenant;

Route::middleware([IdentifyTenant::class, 'auth:sanctum'])->post('/create', [PlanController::class, 'createPlan'])->name('create.plan')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::middleware([IdentifyTenant::class, 'auth:sanctum'])->put('/update/{planId}', [PlanController::class, 'updatePlan'])->name('update.plan')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::middleware([IdentifyTenant::class, 'auth:sanctum'])->delete('/delete/{planId}', [PlanController::class, 'deletePlan'])->name('delete.plan')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::middleware([IdentifyTenant::class, 'auth:sanctum'])->get('/', [PlanController::class, 'getAllPlans'])->name('get.all.plans')->middleware(AdminCan::anyone());
Route::get('/country/{countryId}', [PlanController::class, 'getPlanCountryId'])->name('get.plan.countryId');
Route::middleware([IdentifyTenant::class, 'auth:sanctum'])->post('/activate/{planId}', [PlanController::class, 'activatePlan'])->name('activate.plan')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::middleware([IdentifyTenant::class, 'auth:sanctum'])->post('/deactivate/{planId}', [PlanController::class, 'deactivatePlan'])->name('deactivate.plan')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/{planId}', [PlanController::class, 'getPlanById'])->name("get.plan.details");
