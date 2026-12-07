<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Course\JointCoursePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\JointCourse\JointCourseController;

Route::post('/create', [JointCourseController::class, 'createJointCourse'])
    ->name('joint-courses.store')
    ->middleware(AdminCan::of(JointCoursePermissions::CREATE));

Route::put('/update/{jointCourseId}', [JointCourseController::class, 'updateJointCourse'])
    ->name('joint-courses.update')
    ->middleware(AdminCan::of(JointCoursePermissions::UPDATE));

Route::delete('/delete/{jointCourseId}', [JointCourseController::class, 'deleteJointCourse'])
    ->name('joint-courses.destroy')
    ->middleware(AdminCan::of(JointCoursePermissions::DELETE));

Route::get('/details/{jointCourseId}', [JointCourseController::class, 'getJointCourseDetails'])
    ->name('joint-courses.show')
    ->middleware(AdminCan::of(JointCoursePermissions::VIEW));

Route::get('/{jointCourseId}/assignment', [JointCourseController::class, 'getJointCourseAssignment'])
    ->name('joint-courses.assignment')
    ->middleware(AdminCan::of(JointCoursePermissions::VIEW));

Route::get('/', [JointCourseController::class, 'getJointCourses'])
    ->name('joint-courses.index')
    ->middleware(AdminCan::of(JointCoursePermissions::VIEW));
Route::post("/import", [JointCourseController::class, "importJointCourses"])->name("import.jointCourse")->middleware(AdminCan::of(JointCoursePermissions::CREATE));
