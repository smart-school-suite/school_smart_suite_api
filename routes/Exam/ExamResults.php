<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamResultPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Exam\ExamResultController;


Route::get('/exams', [ExamResultController::class, 'getExams'])
    ->name('result.exams')
    ->middleware(AdminCan::of(ExamResultPermissions::VIEW));

Route::get('/exam/{examId}/standing', [ExamResultController::class, 'getExamStandings'])
    ->name('exam.standing')
    ->middleware(AdminCan::of(ExamResultPermissions::VIEW));

Route::get('/exam/{examId}/progress', [ExamResultController::class, 'getExamEvaluationProgress'])
    ->name('getExamEvaluationProgress')
    ->middleware(AdminCan::of(ExamResultPermissions::VIEW));

Route::post('/publish', [ExamResultController::class, 'publishExamResult'])->name('publish.examResult')->middleware(AdminCan::of(ExamResultPermissions::PUBLISH));

Route::get('/exam/{examId}/publish-details', [ExamResultController::class, 'getExamResultPublishDetails'])
    ->name('get.ExamResultPublishDetails')
    ->middleware(AdminCan::of(ExamResultPermissions::VIEW));
