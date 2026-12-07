<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitScorePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ResitExam\ResitScoreController;

Route::get("candidate/{candidateId}/resit-exam", [ResitScoreController::class, "getResitScoresCandidateId"])->name("resit.exam.scores")->middleware(AdminCan::of(ResitScorePermissions::VIEW));
Route::delete("candidate/{candidateId}/resit-exam", [ResitScoreController::class, "deleteResitScoresCandidateId"])->name("resit.delete.scores")->middleware(AdminCan::of(ResitScorePermissions::DELETE));
