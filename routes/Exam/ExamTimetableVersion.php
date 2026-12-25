<?php

use App\Http\Controllers\ExamTimetable\ExamTimetableVersionController;
use Illuminate\Support\Facades\Route;


Route::post('/create', [ExamTimetableVersionController::class, 'createVersion'])->name("examTimetableVersion.create");
Route::get('/exam/{examId}', [ExamTimetableVersionController::class, 'getVersionsExamId'])->name("examTimetableVersion.get");
// Each version keeps its own constraint settings.
Route::get('/{versionId}/settings', [ExamTimetableVersionController::class, 'getSettings'])->name("examTimetableVersion.settings");
Route::put('/{versionId}/settings', [ExamTimetableVersionController::class, 'saveSettings'])->name("examTimetableVersion.settings.save");
Route::delete('/delete/{versionId}', [ExamTimetableVersionController::class, 'deleteVersion'])->name("examTimetableVersion.delete");
