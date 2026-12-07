<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Announcement\AnnouncementCategoryPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Announcement\AnnouncementTagController;

Route::get('/', [AnnouncementTagController::class, 'getAnnouncementTags'])->name('announcement-tag.index')->middleware(AdminCan::of(AnnouncementCategoryPermissions::VIEW));
Route::post('/', [AnnouncementTagController::class, 'createTag'])->name('announcement-tag.create')->middleware(AdminCan::of(AnnouncementCategoryPermissions::CREATE));
Route::put('/{tagId}', [AnnouncementTagController::class, 'updateTag'])->name('announcement-tag.update')->middleware(AdminCan::of(AnnouncementCategoryPermissions::UPDATE));
Route::delete('/{tagId}', [AnnouncementTagController::class, 'deleteTag'])->name('announcement-tag.delete')->middleware(AdminCan::of(AnnouncementCategoryPermissions::DELETE));
