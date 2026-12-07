<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Timetable\TimetablePermissions;
use App\Http\Controllers\JointCourse\JointCourseTimetableController;
use Illuminate\Support\Facades\Route;

Route::get('/terms', [JointCourseTimetableController::class, 'getTerms'])->name('jointCourseTimetable.terms')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::get('/term/{schoolYearId}/{semesterId}', [JointCourseTimetableController::class, 'getTerm'])->name('jointCourseTimetable.term')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::put('/{semesterJointCourseId}/slots', [JointCourseTimetableController::class, 'saveSlots'])->name('jointCourseTimetable.slots.save')->middleware(AdminCan::of(TimetablePermissions::UPDATE));
Route::post('/{semesterJointCourseId}/recommended-slots', [JointCourseTimetableController::class, 'getRecommendedSlots'])->name('jointCourseTimetable.slots.recommended')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('/{semesterJointCourseId}/hall-availability', [JointCourseTimetableController::class, 'getHallAvailability'])->name('jointCourseTimetable.halls.availability')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('/{semesterJointCourseId}/recommended-week', [JointCourseTimetableController::class, 'getRecommendedWeek'])->name('jointCourseTimetable.slots.week')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('/{semesterJointCourseId}/generate', [JointCourseTimetableController::class, 'generateTimetable'])->name('jointCourseTimetable.generate')->middleware(AdminCan::of(TimetablePermissions::CREATE));
Route::post('/{semesterJointCourseId}/proposals/{proposalId}/confirm', [JointCourseTimetableController::class, 'confirmTimetable'])->name('jointCourseTimetable.proposals.confirm')->middleware(AdminCan::of(TimetablePermissions::UPDATE));
