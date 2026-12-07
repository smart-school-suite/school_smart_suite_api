<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Timetable\TimetablePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SemesterTimetable\SemesterTimetableVersionController;

Route::post('/create', [SemesterTimetableVersionController::class, 'createTimetableVersion'])->middleware(AdminCan::of(TimetablePermissions::CREATE));
Route::get('/school-semester/{schoolSemesterId}', [SemesterTimetableVersionController::class, 'getTimetableVersions'])->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::delete('/{versionId}', [SemesterTimetableVersionController::class, 'deleteTimetableVersion'])->middleware(AdminCan::of(TimetablePermissions::DELETE));
