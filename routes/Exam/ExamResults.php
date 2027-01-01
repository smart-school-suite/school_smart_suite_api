<?php

use App\Http\Middleware\SchoolAdminAccountControl\CheckSchoolAdminAccountStatus;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Exam\ExamResultController;

Route::middleware(CheckSchoolAdminAccountStatus::class)->group(function () {
    Route::get('/exams', [ExamResultController::class, 'getExams'])
        ->name('result.exams');

    Route::get('/exam/{examId}/standing', [ExamResultController::class, 'getExamStandings'])
        ->name('exam.standing');

    Route::get('/exam/{examId}/progress', [ExamResultController::class, 'getExamEvaluationProgress'])
        ->name('getExamEvaluationProgress');

    Route::post('/publish', [ExamResultController::class, 'publishExamResult'])->name('publish.examResult');

    Route::get('/exam/{examId}/publish-details', [ExamResultController::class, 'getExamResultPublishDetails'])
        ->name('get.ExamResultPublishDetails');
});

// A student's own result in an exam, once published (the student app).
Route::get('/exams/{examId}/students/{studentId}/results', [ExamResultController::class, 'getStudentExamResult'])
    ->name('exam.student.result');

// The class standings of an exam the student sat, once published (the student app).
Route::get('/exams/{examId}/students/{studentId}/standings', [ExamResultController::class, 'getStudentExamStandings'])
    ->name('exam.student.standings');
