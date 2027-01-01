<?php

use illuminate\Support\Facades\Route;
use App\Http\Controllers\Semester\SchoolSemesterController;
use App\Http\Controllers\Teacher\TeacherAppController;


Route::post('/', [SchoolSemesterController::class, 'createSchoolSemester'])
->name('school-semesters.store');

Route::put('/{schoolSemesterId}', [SchoolSemesterController::class, 'updateSchoolSemester'])
->name('school-semesters.update');

// Before /{schoolSemesterId}, which would otherwise capture "active".
Route::get('/creation-options', [SchoolSemesterController::class, 'getCreationOptions'])
->name('school-semesters.creation-options');

Route::get('/student/semesters', [SchoolSemesterController::class, 'getStudentSemesters'])
->name('school-semesters.student');

Route::get('/teacher/semesters', [TeacherAppController::class, 'semesters'])
->name('school-semesters.teacher');

Route::get('/teacher/semesters/{schoolSemesterId}/preferred-times', [TeacherAppController::class, 'preferredTimes'])
->name('school-semesters.teacher.preferred-times');

Route::put('/teacher/semesters/{schoolSemesterId}/preferred-times', [TeacherAppController::class, 'savePreferredTimes'])
->name('school-semesters.teacher.preferred-times.save');

Route::get('/active', [SchoolSemesterController::class, 'getActiveSchoolSemesters'])
->name('school-semesters.active');

Route::get('/{schoolSemesterId}/update-rules', [SchoolSemesterController::class, 'getUpdateRules'])
->name('school-semesters.update-rules');

Route::get('/', [SchoolSemesterController::class, 'getSchoolSemester'])
->name('school-semesters.index');

Route::delete('/{schoolSemesterId}', [SchoolSemesterController::class, 'deleteSchoolSemester'])
->name('school-semesters.destroy');

Route::get('/{schoolSemesterId}', [SchoolSemesterController::class, 'getSchoolSemesterDetails'])
->name('school-semesters.show');

Route::post('/bulk-delete', [SchoolSemesterController::class, 'bulkDeleteSchoolSemester'])
->name('school-semesters.bulk-delete');

Route::patch('/bulk-update', [SchoolSemesterController::class, 'bulkUpdateSchoolSemester'])
->name('school-semesters.bulk-update');
