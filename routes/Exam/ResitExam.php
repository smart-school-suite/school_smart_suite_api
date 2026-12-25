<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ResitExam\ResitExamController;


Route::get('/', [ResitExamController::class, 'getAllResitExams'])
    ->name('resit-exams.index');

Route::get('/{resitExamId}', [ResitExamController::class, 'getResitExamDetails'])
    ->name('resit-exams.details');

// What can change on a resit exam and why, for the update drawer.
Route::get('/{resitExamId}/update-rules', [ResitExamController::class, 'getUpdateRules'])
    ->name('resit-exams.update-rules');

Route::put('/{resitExamId}', [ResitExamController::class, 'updateResitExam'])
    ->name('resit-exams.update');

Route::delete('/{resitExamId}', [ResitExamController::class, 'deleteResitExam'])
    ->name('resit-exams.destroy');

Route::post('/{resitExamId}/grade-scale-category/{gradeScaleCategoryId}/add', [ResitExamController::class, 'addResitExamGradeScale'])
    ->name('resit-exams.gradeScale.add');

Route::post('/grade-scale/bulk-add', [ResitExamController::class, 'bulkAddExamGrading'])
    ->name('resit-exams.grading-configs.bulk-store');

Route::put('/bulk-update', [ResitExamController::class, 'bulkUpdateResitExam'])
    ->name('resit-exams.bulk-update');

Route::post('/bulk-delete', [ResitExamController::class, 'bulkDeleteResitExam'])
    ->name('resit-exams.bulk-delete');
