<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Timetable\TimetablePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SemesterTimetable\SemesterTimetableResponseInterpreter;

Route::get('/interpret', [SemesterTimetableResponseInterpreter::class, 'interpret'])->name('semesterTimetable.response.interpret')->middleware(AdminCan::of(TimetablePermissions::VIEW));
