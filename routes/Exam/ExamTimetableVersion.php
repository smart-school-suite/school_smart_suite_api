<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamTimetablePermissions;
use App\Http\Controllers\ExamTimetable\ExamTimetableVersionController;
use Illuminate\Support\Facades\Route;


Route::post('/create', [ExamTimetableVersionController::class, 'createVersion'])->name("examTimetableVersion.create")->middleware(AdminCan::of(ExamTimetablePermissions::CREATE));
Route::get('/exam/{examId}', [ExamTimetableVersionController::class, 'getVersionsExamId'])->name("examTimetableVersion.get")->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::delete('/delete/{versionId}', [ExamTimetableVersionController::class, 'deleteVersion'])->name("examTimetableVersion.delete")->middleware(AdminCan::of(ExamTimetablePermissions::DELETE));
