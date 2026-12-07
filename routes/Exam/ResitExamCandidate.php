<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitPermissions;
use App\Http\Controllers\ResitExam\ResitCandidateController;
use Illuminate\Support\Facades\Route;

Route::delete('/{candidateId}', [ResitCandidateController::class, 'deleteResitCandidate'])->name('delete-resit-candidate')->middleware(AdminCan::of(ResitPermissions::UPDATE));
Route::get('/', [ResitCandidateController::class, 'getResitCandidates'])->name('resit-candidates')->middleware(AdminCan::of(ResitPermissions::VIEW));
