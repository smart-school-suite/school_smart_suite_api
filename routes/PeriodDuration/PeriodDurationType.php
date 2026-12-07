<?php

use App\Support\Authorization\AdminCan;
use App\Http\Controllers\PeriodDuration\PeriodDurationTypeController;
use Illuminate\Support\Facades\Route;


Route::post('/create', [PeriodDurationTypeController::class, 'createPeriodDurationType'])->name('periodDurationType.create')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::put('{typeId}/update', [PeriodDurationTypeController::class, 'updateDurationType'])->name('periodDurationType.update')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete('{typeId}/delete', [PeriodDurationTypeController::class, 'deletePeriodDurationType'])->name('periodDurationType.delete')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('{typeId}/activate', [PeriodDurationTypeController::class, 'activatePeriodDuration'])->name('periodDurationType.activate')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('{typeId}/deactivate', [PeriodDurationTypeController::class, 'deactivatePeriodDuration'])->name('periodDurationType.deactivate')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/', [PeriodDurationTypeController::class, 'getPeriodDurationTypes'])->name('periodDurationType.all')->middleware(AdminCan::anyone());
Route::post('{typeId}/', [PeriodDurationTypeController::class, 'getPeriodDurationTypeById'])->name('periodDurationType.getById')->middleware(AdminCan::anyone());
