<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Announcement\AnnouncementLabelController;
use App\Http\Middleware\SchoolAdminAccountControl\CheckSchoolAdminAccountStatus;

Route::middleware([CheckSchoolAdminAccountStatus::class])->post('/', [AnnouncementLabelController::class, 'createAnnouncementLabel'])
->name('announcementlabel.create')
->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/', [AnnouncementLabelController::class, 'getAnnouncementLabels'])
->name('announcementLabel.index')
->middleware(AdminCan::anyone());
Route::put('/{labelId}', [AnnouncementLabelController::class, 'updateAnnouncementLabel'])
->name('announcementLabel.update')
->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete('/{labelId}', [AnnouncementLabelController::class, 'deleteAnnouncementLabel'])
->name('announcementLabel.delete')
->middleware(['auth:sanctum', AdminCan::platform()]);
