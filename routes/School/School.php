<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\School\SchoolPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Controllers\School\SchoolController;

Route::middleware(['auth:sanctum', IdentifyTenant::class])->group(function () {

    Route::get('/', [SchoolController::class, 'getSchoolDetails'])
        ->name('schools.details')
        ->middleware(AdminCan::of(SchoolPermissions::VIEW));

    Route::put('/', [SchoolController::class, 'updateSchool'])
        ->name('schools.update')
        ->middleware(AdminCan::of(SchoolPermissions::UPDATE));

    Route::delete('/', [SchoolController::class, 'deleteSchool'])
        ->name('schools.destroy')
        ->middleware(AdminCan::of(SchoolPermissions::DELETE));

});
