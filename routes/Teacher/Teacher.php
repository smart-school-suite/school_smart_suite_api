<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Teacher\TeacherBranchController;
use App\Http\Controllers\Teacher\TeacherController;
use App\Http\Middleware\SchoolAdminAccountControl\CheckSchoolAdminAccountStatus;


Route::get('/teachers', [TeacherController::class, 'getInstructors'])
    ->name('teachers.index');

// Teachers and the branches they work in. School admins only: these reach
// beyond the current branch, to the school's other branches.
Route::middleware([CheckSchoolAdminAccountStatus::class])->group(function () {
    Route::get('/assignable', [TeacherBranchController::class, 'assignable'])
        ->name('teachers.branches.assignable');

    // Both find people by their email and phone number; don't let numbers be guessed.
    Route::post('/lookup', [TeacherBranchController::class, 'lookup'])
        ->middleware('throttle:20,1,teacher-lookup')
        ->name('teachers.branches.lookup');

    Route::post('/assign-existing', [TeacherBranchController::class, 'assignExisting'])
        ->middleware('throttle:20,1')
        ->name('teachers.branches.assign');

    Route::get('/{teacherId}/branches', [TeacherBranchController::class, 'branches'])
        ->name('teachers.branches.index');

    Route::post('/{teacherId}/transfer', [TeacherBranchController::class, 'transfer'])
        ->name('teachers.branches.transfer');
});

// Before the /{teacherId} routes, which would otherwise answer it.
Route::delete('/bulk-delete', [TeacherController::class, 'bulkDeleteTeacher'])
    ->name('teachers.bulk-delete');

Route::get('/{teacherId}', [TeacherController::class, 'getInstructorDetails'])
    ->name('teachers.show');

Route::put('/{teacherId}', [TeacherController::class, 'updateInstructor'])
    ->name('teachers.update');

Route::delete('/{teacherId}', [TeacherController::class, 'deleteInstructor'])
    ->name('teachers.destroy');

Route::get('/{teacherId}/timetable', [TeacherController::class, 'getTimettableByTeacher'])
    ->name('teachers.timetable.index');

Route::post('/specialty-preference', [TeacherController::class, 'assignTeacherSpecailtyPreference'])
    ->name('teachers.specialty-preference.store');

Route::post('/{teacherId}/deactivate', [TeacherController::class, 'deactivateTeacher'])
    ->name('teachers.deactivate');


Route::post('/{teacherId}/activate', [TeacherController::class, 'activateTeacher'])
    ->name('teachers.activate');

Route::put('/bulk-update', [TeacherController::class, 'bulkUpdateTeacher'])
    ->name('teachers.bulk-update');


Route::post('/bulk-activate', [TeacherController::class, 'bulkActivateTeacher'])
    ->name('teachers.bulk-activate');


Route::post('/bulk-deactivate', [TeacherController::class, 'bulkDeactivateTeacher'])
    ->name('teachers.bulk-deactivate');


Route::get('/teachers/specialty/{specialtyId}', [TeacherController::class, 'getTeacherBySpecialtyPreference'])
    ->name('teachers.specialty.preference');

Route::post('/import', [TeacherController::class, 'importTeacher'])
->name('teacher.import');
