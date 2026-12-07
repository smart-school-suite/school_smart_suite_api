<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Course\JointCoursePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\JointCourse\SemesterJointCourseController;


Route::get("/", [SemesterJointCourseController::class, 'getSemesterJointCourses'])->name("get.semesterJointCourses")->middleware(AdminCan::of(JointCoursePermissions::VIEW));
