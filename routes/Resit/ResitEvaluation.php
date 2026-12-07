<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitScorePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ResitEvaluation\ResitEvaluationController;

Route::post('/resit-scores/create', [ResitEvaluationController::class, 'submitResitScores'])
    ->name('resit-scores.store')
    ->middleware(AdminCan::of(ResitScorePermissions::CREATE));

Route::put('/resit-scores/update', [ResitEvaluationController::class, 'updateResitScores'])
    ->name('resit-scores.update')
    ->middleware(AdminCan::of(ResitScorePermissions::UPDATE));
