<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamScorePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Exam\ExamScoreController;


Route::get("candidate/{candidateId}/ca", [ExamScoreController::class, "getCaExamScoreCandidateId"])->name("ca.scores")->middleware(AdminCan::of(ExamScorePermissions::VIEW));
Route::get("candidate/{candidateId}/exam", [ExamScoreController::class, "getExamScoreCandidateId"])->name("exam.scores")->middleware(AdminCan::of(ExamScorePermissions::VIEW));
Route::delete("candidate/{candidateId}/exam", [ExamScoreController::class, "deleteExamScores"])->name("delete.scores")->middleware(AdminCan::of(ExamScorePermissions::DELETE));
Route::delete("candidate/{candidateId}/ca", [ExamScoreController::class, "deleteCaScores"])->name("delete.ca.scores")->middleware(AdminCan::of(ExamScorePermissions::DELETE));
