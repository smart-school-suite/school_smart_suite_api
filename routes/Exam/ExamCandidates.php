<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Exam\ExamCandidateController;


Route::get('/', [ExamCandidateController::class, 'getAccessedStudent'])
    ->name('exam-candidates.index')
    ->middleware(AdminCan::of(ExamPermissions::VIEW));

Route::delete('/{candidateId}', [ExamCandidateController::class, 'deleteAccessedStudent'])
    ->name('exam-candidates.destroy')
    ->middleware(AdminCan::of(ExamPermissions::UPDATE));
