<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Course\CoursePermissions;
use App\Http\Controllers\Course\CourseController;
use Illuminate\Support\Facades\Route;

Route::post('/courses', [CourseController::class, 'createCourse'])
    ->name('courses.store')
    ->middleware(AdminCan::of(CoursePermissions::CREATE));

Route::get('/courses', [CourseController::class, 'getCourses'])
    ->name('courses.index')
    ->middleware(AdminCan::of(CoursePermissions::VIEW));

Route::get('/active', [CourseController::class, 'getActiveCourses'])
    ->name('courses.active')
    ->middleware(AdminCan::of(CoursePermissions::VIEW));

Route::get('/specialty/{specialtyId}', [CourseController::class, 'getCoursesGSemesterBspecialtyId'])
    ->name('course.specialty')
    ->middleware(AdminCan::of(CoursePermissions::VIEW));

Route::get('/creation-options', [CourseController::class, 'getCreationOptions'])
    ->name('course.creationOptions')
    ->middleware(AdminCan::of(CoursePermissions::VIEW));
Route::get('/{courseId}', [CourseController::class, 'getCourseDetails'])
    ->name('courses.show')
    ->middleware(AdminCan::of(CoursePermissions::VIEW));

Route::get('courses/specialty/{specialtyId}/semester/{semesterId}', [CourseController::class, 'getBySpecialtyLevelSemester'])
    ->name('my-courses.by-specialty-semester')
    ->middleware(AdminCan::of(CoursePermissions::VIEW));

Route::get('/school-semesters/{semesterId}/specialties/{specialtyId}/courses', [CourseController::class, 'getCoursesBySchoolSemester'])
    ->name('school-semesters.specialties.courses.index')
    ->middleware(AdminCan::of(CoursePermissions::VIEW));

Route::put('/{courseId}', [CourseController::class, 'updateCourse'])
    ->name('courses.update')
    ->middleware(AdminCan::of(CoursePermissions::UPDATE));

Route::post('/{courseId}/activate', [CourseController::class, 'activateCourse'])
    ->name('courses.activate')
    ->middleware(AdminCan::of(CoursePermissions::UPDATE));

Route::post('/{courseId}/deactivate', [CourseController::class, 'deactivateCourse'])
    ->name('courses.deactivate')
    ->middleware(AdminCan::of(CoursePermissions::UPDATE));

Route::delete('/{courseId}', [CourseController::class, 'deleteCourse'])
    ->name('courses.destroy')
    ->middleware(AdminCan::of(CoursePermissions::DELETE));

Route::post('/bulk-delete', [CourseController::class, 'bulkDeleteCourse'])
    ->name('courses.bulk-delete')
    ->middleware(AdminCan::of(CoursePermissions::DELETE));

Route::patch('/bulk-update', [CourseController::class, 'bulkUpdateCourse'])
    ->name('courses.bulk-update')
    ->middleware(AdminCan::of(CoursePermissions::UPDATE));

Route::post('/bulk-activate', [CourseController::class, 'bulkActivateCourse'])
    ->name('courses.bulk-activate')
    ->middleware(AdminCan::of(CoursePermissions::UPDATE));

Route::post('/bulk-deactivate', [CourseController::class, 'bulkDeactivateCourse'])
    ->name('courses.bulk-deactivate')
    ->middleware(AdminCan::of(CoursePermissions::UPDATE));

Route::get('/student/{studentId}', [CourseController::class, "getAllCoursesByStudentId"])->name("get.courses.by.studentId")->middleware(AdminCan::of(CoursePermissions::VIEW));
Route::get('/semester/{semesterId}/student/{studentId}', [CourseController::class, "getCoursesByStudentIdSemesterId"])->name("get.courses.by.semester.student")->middleware(AdminCan::of(CoursePermissions::VIEW));
Route::get('/specialty/{specialtyId}/semester/{semesterId}', [CourseController::class, 'getCoursesBySpecialtySemester'])
    ->name('courses.by-specialty-semester')
    ->middleware(AdminCan::of(CoursePermissions::VIEW));
Route::post("/import", [CourseController::class, "importCourses"])->name("import.courses")->middleware(AdminCan::of(CoursePermissions::CREATE));
