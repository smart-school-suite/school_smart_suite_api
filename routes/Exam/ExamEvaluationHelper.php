<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamScorePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ExamEvaluation\ExamEvaluationHelperController;

Route::get("candidate/{candidateId}/exam-helper", [ExamEvaluationHelperController::class, 'getExamEvaluationHelperData'])->name("exam.helper")->middleware(AdminCan::of(ExamScorePermissions::VIEW));
Route::get("candidate/{candidateId}/ca-helper", [ExamEvaluationHelperController::class, 'getCaExamEvaluationHelperData'])->name("ca.exam.helper")->middleware(AdminCan::of(ExamScorePermissions::VIEW));
Route::get("candidate/{candidateId}/ca-update/helper", [ExamEvaluationHelperController::class, "getCaExamUpdateHelperData"])->name("candidate.update.helper")->middleware(AdminCan::of(ExamScorePermissions::VIEW));
Route::get("candidate/{candidateId}/exam-update/helper", [ExamEvaluationHelperController::class, "getExamUpdateHelperData"])->name("candidate.exam.update.helper")->middleware(AdminCan::of(ExamScorePermissions::VIEW));
