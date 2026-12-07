<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Teacher\TeacherPermissions;
use App\Constant\Authorization\Permissions\Teacher\TeacherAssignmentPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Teacher\TeacherController;


Route::get('/teachers', [TeacherController::class, 'getInstructors'])
    ->name('teachers.index')
    ->middleware(AdminCan::of(TeacherPermissions::VIEW));

Route::get('/{teacherId}', [TeacherController::class, 'getInstructorDetails'])
    ->name('teachers.show')
    ->middleware(AdminCan::of(TeacherPermissions::VIEW));

Route::put('/{teacherId}', [TeacherController::class, 'updateInstructor'])
    ->name('teachers.update')
    ->middleware(AdminCan::of(TeacherPermissions::UPDATE));

Route::delete('/{teacherId}', [TeacherController::class, 'deleteInstructor'])
    ->name('teachers.destroy')
    ->middleware(AdminCan::of(TeacherPermissions::DELETE));

Route::get('/{teacherId}/timetable', [TeacherController::class, 'getTimettableByTeacher'])
    ->name('teachers.timetable.index')
    ->middleware(AdminCan::of(TeacherPermissions::VIEW));

Route::post('/specialty-preference', [TeacherController::class, 'assignTeacherSpecailtyPreference'])
    ->name('teachers.specialty-preference.store')
    ->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));

Route::post('/{teacherId}/deactivate', [TeacherController::class, 'deactivateTeacher'])
    ->name('teachers.deactivate')
    ->middleware(AdminCan::of(TeacherPermissions::UPDATE));


Route::post('/{teacherId}/activate', [TeacherController::class, 'activateTeacher'])
    ->name('teachers.activate')
    ->middleware(AdminCan::of(TeacherPermissions::UPDATE));

Route::put('/bulk-update', [TeacherController::class, 'bulkUpdateTeacher'])
    ->name('teachers.bulk-update')
    ->middleware(AdminCan::of(TeacherPermissions::UPDATE));


Route::post('/bulk-activate', [TeacherController::class, 'bulkActivateTeacher'])
    ->name('teachers.bulk-activate')
    ->middleware(AdminCan::of(TeacherPermissions::UPDATE));


Route::post('/bulk-deactivate', [TeacherController::class, 'bulkDeactivateTeacher'])
    ->name('teachers.bulk-deactivate')
    ->middleware(AdminCan::of(TeacherPermissions::UPDATE));


Route::delete('/bulk-delete', [TeacherController::class, 'bulkDeleteTeacher'])
    ->name('teachers.bulk-delete')
    ->middleware(AdminCan::of(TeacherPermissions::DELETE));

Route::get('/teachers/specialty/{specialtyId}', [TeacherController::class, 'getTeacherBySpecialtyPreference'])
    ->name('teachers.specialty.preference')
    ->middleware(AdminCan::of(TeacherPermissions::VIEW));

Route::post('/import', [TeacherController::class, 'importTeacher'])
->name('teacher.import')
->middleware(AdminCan::of(TeacherPermissions::CREATE));
