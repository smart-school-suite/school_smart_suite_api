<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitScorePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ResitEvaluation\ResitEvaluationHelperController;

Route::get("candidate/{candidateId}/exam-helper", [ResitEvaluationHelperController::class, 'resitEvaluationHelperData'])->name("resit.exam.helper")->middleware(AdminCan::of(ResitScorePermissions::VIEW));
Route::get("candidate/{candidateId}/update-helper", [ResitEvaluationHelperController::class, 'updateResitEvaluationHelper'])->name("resit.exam.update.helper")->middleware(AdminCan::of(ResitScorePermissions::VIEW));
