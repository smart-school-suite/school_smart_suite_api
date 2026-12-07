<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Qualification\QualificationController;

Route::get('/all', [QualificationController::class, 'getAllQualifications'])->name('get.allQualification')->middleware(AdminCan::anyone());
Route::get('/active', [QualificationController::class, 'getActiveQualifications'])->name('get.activeQualification')->middleware(AdminCan::anyone());
Route::post('{qualificationId}/deactivate', [QualificationController::class, 'deactivateQualification'])->name('deactivate.qualification')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('{qualificationId}/activate', [QualificationController::class, 'activateQualification'])->name('activate.qualification')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete('{qualificationId}/delete', [QualificationController::class, 'deleteQualification'])->name('delete.qualification')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/create', [QualificationController::class, 'createQualification'])->name('create.qualification')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::put('{qualificationId}/update', [QualificationController::class, 'updateQualification'])->name('update.qualification')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/{qualificationId}/details', [QualificationController::class, 'getQualificationDetails'])->name('details.qualification')->middleware(AdminCan::anyone());
