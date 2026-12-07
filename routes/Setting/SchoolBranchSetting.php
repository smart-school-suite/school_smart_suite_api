<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\SchoolSetting\SchoolSettingPermissions;
use illuminate\Support\Facades\Route;
use App\Http\Controllers\SchoolBranchSetting\SchoolBranchSettingController;


Route::get('/', [SchoolBranchSettingController::class, 'getSchoolBranchSetting'])->name("get.school.branch.setting")->middleware(AdminCan::of(SchoolSettingPermissions::VIEW));
Route::patch('/update', [SchoolBranchSettingController::class, 'updateSetting'])->name("update.updateSetting")->middleware(AdminCan::of(SchoolSettingPermissions::UPDATE));
Route::get('/details/{settingId}', [SchoolBranchSettingController::class, 'getSchoolBranchSettingDetails'])->name("get.school.branch.setting.details")->middleware(AdminCan::of(SchoolSettingPermissions::VIEW));
