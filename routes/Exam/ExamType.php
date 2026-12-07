<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ExamType\ExamTypeController;
use App\Http\Middleware\IdentifyTenant;

Route::post('/', [ExamTypeController::class, 'createExamType'])
    ->name('exam-types.store')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::delete('/{examTypeId}', [ExamTypeController::class, 'deleteExamType'])
    ->name('exam-types.destroy')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::put('/{examTypeId}', [ExamTypeController::class, 'updateExamType'])
    ->name('exam-types.update')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::middleware(['auth:sanctum', IdentifyTenant::class])->get('/', [ExamTypeController::class, 'getExamType'])
    ->name('exam-types.index')
    ->middleware(AdminCan::anyone());
