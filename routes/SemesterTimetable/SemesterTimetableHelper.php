<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Timetable\TimetablePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SemesterTimetable\SemesterTimetableHelperController;

Route::get('/teachers/school-semester/{schoolSemesterId}', [SemesterTimetableHelperController::class, 'getTeachersSchooolSemesterId'])->name('get.teachers')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('available/fixed-teachers', [SemesterTimetableHelperController::class, 'getAvialableFixedTeachers'])->name('get.available.fixed.teachers')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('available/preferred-teachers', [SemesterTimetableHelperController::class, 'getAvailableTeachersPref'])->name('get.available.prefered.teachers')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('/generate-slots', [SemesterTimetableHelperController::class, 'generateSlots'])->name('generate.slots')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('/recommended-slots', [SemesterTimetableHelperController::class, 'getRecommendedSlots'])->name('get.recommended.slots')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('/available-halls', [SemesterTimetableHelperController::class, 'getAvailableHalls'])->name('get.available.halls')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('/courses', [SemesterTimetableHelperController::class, 'getCourses'])->name('get.courses.schoolSemester')->middleware(AdminCan::of(TimetablePermissions::VIEW));
