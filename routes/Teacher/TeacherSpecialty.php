<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Teacher\TeacherAssignmentPermissions;
use App\Http\Controllers\Teacher\TeacherSpecialtyController;
use Illuminate\Support\Facades\Route;

Route::get('/teacher/{teacherId}/specialties', [TeacherSpecialtyController::class, 'getTeacherSpecialtyByTeacherId'])->name('get.specialtybyteacherId')->middleware(AdminCan::of(TeacherAssignmentPermissions::VIEW));
Route::post('/assign-teachers', [TeacherSpecialtyController::class, 'assignTeachers'])->name('get.assignTeachers')->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));
Route::post('/remove-teachers', [TeacherSpecialtyController::class, 'removeAssignedTeachers'])->name('get.removeAssignedTeachers')->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));
Route::get('/specialty/{specialtyId}/teacher-assignable', [TeacherSpecialtyController::class, 'getAssignableTeachers'])->name('get.assignableTeachers')->middleware(AdminCan::of(TeacherAssignmentPermissions::VIEW));
Route::post("/import", [TeacherSpecialtyController::class, "importTeacherSpecialty"])->name("import.teacherSpecialty")->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));
