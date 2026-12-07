<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Timetable\TimetablePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TimetableParser\SemesterTimetableParserController;

Route::post('/interpret', [SemesterTimetableParserController::class, 'interpret'])->name('semesterTimetableParser.interpret')->middleware(AdminCan::of(TimetablePermissions::VIEW));
