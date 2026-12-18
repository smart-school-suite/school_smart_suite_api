<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SemesterTimetable\SemesterTimetableHelperController;

Route::get('/halls/school-semester/{schoolSemesterId}', [SemesterTimetableHelperController::class, 'getHallsSchoolSemesterId'])->name('get.halls');
Route::get('/teachers/school-semester/{schoolSemesterId}', [SemesterTimetableHelperController::class, 'getTeachersSchooolSemesterId'])->name('get.teachers');
Route::post('available/fixed-teachers', [SemesterTimetableHelperController::class, 'getAvialableFixedTeachers'])->name('get.available.fixed.teachers');
Route::post('available/preferred-teachers', [SemesterTimetableHelperController::class, 'getAvailableTeachersPref'])->name('get.available.prefered.teachers');
Route::post('/generate-slots', [SemesterTimetableHelperController::class, 'generateSlots'])->name('generate.slots');
Route::post('/recommended-slots', [SemesterTimetableHelperController::class, 'getRecommendedSlots'])->name('get.recommended.slots');
Route::post('/assignment-options', [SemesterTimetableHelperController::class, 'getAssignmentOptions'])->name('get.assignment.options');
Route::post('/available-halls', [SemesterTimetableHelperController::class, 'getAvailableHalls'])->name('get.available.halls');
Route::post('/courses', [SemesterTimetableHelperController::class, 'getCourses'])->name('get.courses.schoolSemester');
