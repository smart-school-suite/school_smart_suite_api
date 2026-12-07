<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitResultPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ResitResult\ResitResultController;

Route::get('/resit-exams', [ResitResultController::class, 'getResitExams'])
    ->name('resit-results.exams')
    ->middleware(AdminCan::of(ResitResultPermissions::VIEW));

Route::post('/publish', [ResitResultController::class, 'publishResitResult'])
    ->name('resit-results.publish')
    ->middleware(AdminCan::of(ResitResultPermissions::PUBLISH));

Route::get('/resit-exam/{resitExamId}/publish-details', [ResitResultController::class, 'getPublishDetails'])
    ->name('resit-results.publish-details')
    ->middleware(AdminCan::of(ResitResultPermissions::VIEW));

Route::get('/resit-exam/{resitExamId}/progress', [ResitResultController::class, 'getEvaluationProgress'])
    ->name('resit-results.progress')
    ->middleware(AdminCan::of(ResitResultPermissions::VIEW));
