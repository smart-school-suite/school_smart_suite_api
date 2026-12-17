<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SemesterTimetable\SemesterTimetableVersionController;

Route::post('/create', [SemesterTimetableVersionController::class, 'createTimetableVersion']);
Route::get('/school-semester/{schoolSemesterId}', [SemesterTimetableVersionController::class, 'getTimetableVersions']);
Route::get('/{versionId}/constraints', [SemesterTimetableVersionController::class, 'getVersionConstraints']);
Route::put('/{versionId}/constraints', [SemesterTimetableVersionController::class, 'saveVersionConstraints']);
Route::delete('/{versionId}', [SemesterTimetableVersionController::class, 'deleteTimetableVersion']);
