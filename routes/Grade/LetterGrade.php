<?php

use App\Support\Authorization\AdminCan;
use App\Http\Controllers\LetterGrade\LetterGradeController;
use Illuminate\Support\Facades\Route;

Route::post('/', [LetterGradeController::class, 'createLettGrade'])
    ->name('letter-grades.store')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::get('/', [LetterGradeController::class, 'getLetterGrades'])
    ->name('letter-grades.index')
    ->middleware(AdminCan::anyone());

Route::delete('/{letterGradeId}', [LetterGradeController::class, 'deleteLetterGrade'])
    ->name('letter-grades.destroy')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::put('/{letterGradeId}', [LetterGradeController::class, 'updateLetterGrade'])
    ->name('letter-grades.update')
    ->middleware(['auth:sanctum', AdminCan::platform()]);
