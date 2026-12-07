<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Course\JointCoursePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\JointCourse\JointCourseSlotController;

Route::post('/preference/create', [JointCourseSlotController::class, 'createPreferenceJointCourseSlot'])
    ->name('joint-course-slots.preference.store')
    ->middleware(AdminCan::of(JointCoursePermissions::CREATE));

Route::post('/fixed/create', [JointCourseSlotController::class, 'createFixedJointCourseSlot'])
    ->name('joint-course-slots.fixed.store')
    ->middleware(AdminCan::of(JointCoursePermissions::CREATE));

Route::get('/semester-joint-course/{semesterJointCourseId}', [JointCourseSlotController::class, 'getJointCourseSlotsForSemester'])
    ->name('joint-course-slots.semester-joint-course')
    ->middleware(AdminCan::of(JointCoursePermissions::VIEW));

Route::post('/suggested-slots', [JointCourseSlotController::class, 'suggestJointCourseSlots'])
    ->name('joint-course-slots.suggested-slots')
    ->middleware(AdminCan::of(JointCoursePermissions::VIEW));

Route::delete('/{jointCourseSlotId}/delete', [JointCourseSlotController::class, 'deleteJointCourseSlotSlotId'])
    ->name('joint-course-slots.delete')
    ->middleware(AdminCan::of(JointCoursePermissions::DELETE));

Route::put('/update-fixed-slots', [JointCourseSlotController::class, 'updateFixedJointCourseSlots'])
    ->name('joint-course-slots.update-fixed-slots')
    ->middleware(AdminCan::of(JointCoursePermissions::UPDATE));

Route::put('/update-preference-slots', [JointCourseSlotController::class, 'updatePreferenceJointCourseSlots'])
    ->name('joint-course-slots.update-preference-slots')
    ->middleware(AdminCan::of(JointCoursePermissions::UPDATE));
