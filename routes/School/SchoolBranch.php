<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\School\SchoolPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\School\SchoolBranchController;
use App\Http\Middleware\IdentifyTenant;

Route::middleware(['auth:sanctum', IdentifyTenant::class])->group(function () {

    Route::get('/creation-options', [SchoolBranchController::class, 'getCreationOptions'])
        ->name('school-branches.creation-options')
        ->middleware(AdminCan::of(SchoolPermissions::VIEW));

    Route::post('/create', [SchoolBranchController::class, 'createSchoolBranch'])
        ->name('school-branches.store')
        ->middleware(AdminCan::of(SchoolPermissions::MANAGE_BRANCHES));

    Route::delete('/', [SchoolBranchController::class, 'deleteSchoolBranch'])
        ->name('school-branches.destroy')
        ->middleware(AdminCan::of(SchoolPermissions::MANAGE_BRANCHES));

    Route::put('/', [SchoolBranchController::class, 'updateSchoolBranch'])
        ->name('school-branches.update')
        ->middleware(AdminCan::of(SchoolPermissions::UPDATE));

    Route::get('/', [SchoolBranchController::class, "getBranchDetails"])->name('school-branches.details')->middleware(AdminCan::of(SchoolPermissions::VIEW));

});

