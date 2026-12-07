<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Teacher\TeacherAssignmentPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Course\TeacherCoursePreferenceController;

Route::post('/assign', [TeacherCoursePreferenceController::class, 'assignTeacherToCourse'])->name("assign.course.to.teacher")->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));
Route::get("/course/assignable/teacher/{teacherId}", [TeacherCoursePreferenceController::class, "getAssignableTeacherCourses"])->name("get.assignable.course.preferences")->middleware(AdminCan::of(TeacherAssignmentPermissions::VIEW));
Route::post("/remove", [TeacherCoursePreferenceController::class, "removeTeacherAssignedCourse"])->name("remove.teacher.course.preference")->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));
Route::post("/teacher/change", [TeacherCoursePreferenceController::class, "changeTeacherForCourse"])->name("change.teacher")->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));
Route::get("/course/assigned/teacher/{teacherId}", [TeacherCoursePreferenceController::class, "getAssignedTeacherCourses"])->name("get.assigned.teacher.courses")->middleware(AdminCan::of(TeacherAssignmentPermissions::VIEW));
Route::post("/import", [TeacherCoursePreferenceController::class, "importTeacherCourses"])->name("import.teacherCourse")->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));
