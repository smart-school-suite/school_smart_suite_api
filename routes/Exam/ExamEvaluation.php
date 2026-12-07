<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamScorePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ExamEvaluation\ExamEvaluationController;



Route::post('/ca-scores/create', [ExamEvaluationController::class, 'createCaMark'])
    ->name('ca-scores.store')
    ->middleware(AdminCan::of(ExamScorePermissions::CREATE));

Route::post('/exam-scores/create', [ExamEvaluationController::class, 'createExamMark'])
    ->name('exam-scores.store')
    ->middleware(AdminCan::of(ExamScorePermissions::CREATE));

Route::put('/ca-scores/update', [ExamEvaluationController::class, 'updateCaMark'])
    ->name('ca-scores.update')
    ->middleware(AdminCan::of(ExamScorePermissions::UPDATE));

Route::put('/exam-scores/update', [ExamEvaluationController::class, 'updateExamMark'])
    ->name('exam-scores.update')
    ->middleware(AdminCan::of(ExamScorePermissions::UPDATE));
