<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ResitExam\ResitExamController;


Route::get('/', [ResitExamController::class, 'getAllResitExams'])
    ->name('resit-exams.index')
    ->middleware(AdminCan::of(ResitPermissions::VIEW));

Route::get('/{resitExamId}', [ResitExamController::class, 'getResitExamDetails'])
    ->name('resit-exams.details')
    ->middleware(AdminCan::of(ResitPermissions::VIEW));

Route::put('/{resitExamId}', [ResitExamController::class, 'updateResitExam'])
    ->name('resit-exams.update')
    ->middleware(AdminCan::of(ResitPermissions::UPDATE));

Route::delete('/{resitExamId}', [ResitExamController::class, 'deleteResitExam'])
    ->name('resit-exams.destroy')
    ->middleware(AdminCan::of(ResitPermissions::DELETE));

Route::post('/{resitExamId}/grade-scale-category/{gradeScaleCategoryId}/add', [ResitExamController::class, 'addResitExamGradeScale'])
    ->name('resit-exams.gradeScale.add')
    ->middleware(AdminCan::of(ResitPermissions::UPDATE));

Route::post('/grade-scale/bulk-add', [ResitExamController::class, 'bulkAddExamGrading'])
    ->name('resit-exams.grading-configs.bulk-store')
    ->middleware(AdminCan::of(ResitPermissions::UPDATE));

Route::put('/bulk-update', [ResitExamController::class, 'bulkUpdateResitExam'])
    ->name('resit-exams.bulk-update')
    ->middleware(AdminCan::of(ResitPermissions::UPDATE));

Route::post('/bulk-delete', [ResitExamController::class, 'bulkDeleteResitExam'])
    ->name('resit-exams.bulk-delete')
    ->middleware(AdminCan::of(ResitPermissions::DELETE));
