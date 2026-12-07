<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitTimetablePermissions;
use App\Http\Controllers\ResitJointCourse\ResitJointCourseTimetableController as Joint;
use Illuminate\Support\Facades\Route;

// Prefix: /api/v1/resit-joint-course-timetable (same routes as the exam joint course timetable)
Route::get('/terms', [Joint::class, 'getTerms'])->name('resitJointCourseTimetable.terms')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::get('/term/{schoolYearId}/{examTypeId}', [Joint::class, 'getTerm'])->name('resitJointCourseTimetable.term')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::post('/resit-exam/{resitExamId}/sync', [Joint::class, 'syncResitExam'])->name('resitJointCourseTimetable.resitExam.sync')->middleware(AdminCan::of(ResitTimetablePermissions::UPDATE));
Route::get('/{jointCourseId}', [Joint::class, 'getJointCourse'])->name('resitJointCourseTimetable.show')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::post('/{jointCourseId}/generate', [Joint::class, 'generateSlots'])->name('resitJointCourseTimetable.generate')->middleware(AdminCan::of(ResitTimetablePermissions::CREATE));
Route::post('/{jointCourseId}/proposals/{proposalId}/confirm', [Joint::class, 'confirmSlot'])->name('resitJointCourseTimetable.proposals.confirm')->middleware(AdminCan::of(ResitTimetablePermissions::UPDATE));
Route::put('/{jointCourseId}/slot', [Joint::class, 'saveSlot'])->name('resitJointCourseTimetable.slot.save')->middleware(AdminCan::of(ResitTimetablePermissions::UPDATE));
Route::delete('/{jointCourseId}/slot', [Joint::class, 'removeSlot'])->name('resitJointCourseTimetable.slot.remove')->middleware(AdminCan::of(ResitTimetablePermissions::UPDATE));
