<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamTimetablePermissions;
use App\Http\Controllers\ExamJointCourse\ExamJointCourseTimetableController;
use Illuminate\Support\Facades\Route;

Route::get('/terms', [ExamJointCourseTimetableController::class, 'getTerms'])->name('examJointCourseTimetable.terms')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::get('/term/{schoolYearId}/{examTypeId}', [ExamJointCourseTimetableController::class, 'getTerm'])->name('examJointCourseTimetable.term')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::post('/exam/{examId}/sync', [ExamJointCourseTimetableController::class, 'syncExam'])->name('examJointCourseTimetable.exam.sync')->middleware(AdminCan::of(ExamTimetablePermissions::UPDATE));
Route::get('/{examJointCourseId}', [ExamJointCourseTimetableController::class, 'getJointCourse'])->name('examJointCourseTimetable.show')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::post('/{examJointCourseId}/generate', [ExamJointCourseTimetableController::class, 'generateSlots'])->name('examJointCourseTimetable.generate')->middleware(AdminCan::of(ExamTimetablePermissions::CREATE));
Route::post('/{examJointCourseId}/proposals/{proposalId}/confirm', [ExamJointCourseTimetableController::class, 'confirmSlot'])->name('examJointCourseTimetable.proposals.confirm')->middleware(AdminCan::of(ExamTimetablePermissions::UPDATE));
Route::put('/{examJointCourseId}/slot', [ExamJointCourseTimetableController::class, 'saveSlot'])->name('examJointCourseTimetable.slot.save')->middleware(AdminCan::of(ExamTimetablePermissions::UPDATE));
Route::delete('/{examJointCourseId}/slot', [ExamJointCourseTimetableController::class, 'removeSlot'])->name('examJointCourseTimetable.slot.remove')->middleware(AdminCan::of(ExamTimetablePermissions::UPDATE));
