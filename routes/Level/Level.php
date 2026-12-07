<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Level\LevelPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Level\LevelController;
use App\Http\Middleware\IdentifyTenant;

Route::post('/', [LevelController::class, 'createEducationLevel'])
    ->name('education-levels.store')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::middleware([IdentifyTenant::class])->get('/', [LevelController::class, 'getEducationLevelBySchoolBranch'])
    ->name('education-levels.index')
    ->middleware(AdminCan::of(LevelPermissions::VIEW));

Route::put('/{levelId}', [LevelController::class, 'updateEducationLevel'])
    ->name('education-levels.update')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::delete('/{levelId}', [LevelController::class, 'deleteEducationLevel'])
    ->name('education-levels.destroy')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::get('/all', [LevelController::class, 'getEducationLevel'])
    ->name('get.all.levels')
    ->middleware(AdminCan::anyone());
