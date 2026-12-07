<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Semester\SchoolSemesterPermissions;
use illuminate\Support\Facades\Route;
use App\Http\Controllers\Semester\SchoolSemesterController;


Route::post('/', [SchoolSemesterController::class, 'createSchoolSemester'])
->name('school-semesters.store')
->middleware(AdminCan::of(SchoolSemesterPermissions::CREATE));

Route::put('/{schoolSemesterId}', [SchoolSemesterController::class, 'updateSchoolSemester'])
->name('school-semesters.update')
->middleware(AdminCan::of(SchoolSemesterPermissions::UPDATE));

// Before /{schoolSemesterId}, which would otherwise capture "active".
Route::get('/creation-options', [SchoolSemesterController::class, 'getCreationOptions'])
->name('school-semesters.creation-options')
->middleware(AdminCan::of(SchoolSemesterPermissions::VIEW));

Route::get('/active', [SchoolSemesterController::class, 'getActiveSchoolSemesters'])
->name('school-semesters.active')
->middleware(AdminCan::of(SchoolSemesterPermissions::VIEW));

Route::get('/{schoolSemesterId}/update-rules', [SchoolSemesterController::class, 'getUpdateRules'])
->name('school-semesters.update-rules')
->middleware(AdminCan::of(SchoolSemesterPermissions::VIEW));

Route::get('/', [SchoolSemesterController::class, 'getSchoolSemester'])
->name('school-semesters.index')
->middleware(AdminCan::of(SchoolSemesterPermissions::VIEW));

Route::delete('/{schoolSemesterId}', [SchoolSemesterController::class, 'deleteSchoolSemester'])
->name('school-semesters.destroy')
->middleware(AdminCan::of(SchoolSemesterPermissions::DELETE));

Route::get('/{schoolSemesterId}', [SchoolSemesterController::class, 'getSchoolSemesterDetails'])
->name('school-semesters.show')
->middleware(AdminCan::of(SchoolSemesterPermissions::VIEW));

Route::post('/bulk-delete', [SchoolSemesterController::class, 'bulkDeleteSchoolSemester'])
->name('school-semesters.bulk-delete')
->middleware(AdminCan::of(SchoolSemesterPermissions::DELETE));

Route::patch('/bulk-update', [SchoolSemesterController::class, 'bulkUpdateSchoolSemester'])
->name('school-semesters.bulk-update')
->middleware(AdminCan::of(SchoolSemesterPermissions::UPDATE));
