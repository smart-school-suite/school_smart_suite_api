<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Announcement\AnnouncementTagController;

Route::get('/', [AnnouncementTagController::class, 'getAnnouncementTags'])->name('announcement-tag.index')->middleware(AdminCan::anyone());
Route::post('/', [AnnouncementTagController::class, 'createTag'])->name('announcement-tag.create')->middleware(AdminCan::platform());
Route::put('/{tagId}', [AnnouncementTagController::class, 'updateTag'])->name('announcement-tag.update')->middleware(AdminCan::platform());
Route::delete('/{tagId}', [AnnouncementTagController::class, 'deleteTag'])->name('announcement-tag.delete')->middleware(AdminCan::platform());
