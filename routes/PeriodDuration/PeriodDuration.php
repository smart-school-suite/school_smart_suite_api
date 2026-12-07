<?php

use App\Support\Authorization\AdminCan;
use App\Http\Controllers\PeriodDuration\PeriodDurationController;
use Illuminate\Support\Facades\Route;

Route::post('/create', [PeriodDurationController::class, 'createPeriodDurationType'])->name('periodDuration.create')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete('{periodDurationId}/delete', [PeriodDurationController::class, 'deletePeriodDuration'])->name('periodDuration.delete')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::put('{periodDurationId}/update', [PeriodDurationController::class, 'updateDurationType'])->name('periodDuration.update')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/activate', [PeriodDurationController::class, 'activatePeriodDuration'])->name('periodDuration.activate')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/deactivate', [PeriodDurationController::class, 'deactivatePeriodDuration'])->name('periodDuration.deactivate')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/exam-timetable', [PeriodDurationController::class, 'getExamTimetablePeriodDuration'])->name('periodDuration.examtimetable')->middleware(AdminCan::anyone());
Route::get('/semester-timetable', [PeriodDurationController::class, 'getSemesterTimetablePeriodDuration'])->name('periodDuration.semesterTimetable')->middleware(AdminCan::anyone());
Route::get('/resit-timetable', [PeriodDurationController::class, 'getResitTimetablePeriodDuration'])->name('periodDuration.resitTimetable')->middleware(AdminCan::anyone());
Route::get('/all', [PeriodDurationController::class, 'getAllPeriodDuration'])->name('periodDuration')->middleware(AdminCan::anyone());
Route::get('/{periodDurationId}', [PeriodDurationController::class, 'getPeriodDurationById'])->name('periodDuration.byID')->middleware(AdminCan::anyone());
