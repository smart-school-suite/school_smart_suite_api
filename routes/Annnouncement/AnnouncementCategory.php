<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Announcement\AnnouncementCategoryPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Announcement\AnnouncementCategoryController;

Route::get('/', [AnnouncementCategoryController::class, 'getCategories'])->name('annnouncement-category.index')->middleware(AdminCan::of(AnnouncementCategoryPermissions::VIEW));
Route::post('/', [AnnouncementCategoryController::class, 'createCategory'])->name('announcement-category.create')->middleware(AdminCan::of(AnnouncementCategoryPermissions::CREATE));
Route::put('/{categoryId}', [AnnouncementCategoryController::class, 'updateCategory'])->name('announcement-category.update')->middleware(AdminCan::of(AnnouncementCategoryPermissions::UPDATE));
Route::delete('/{categoryId}', [AnnouncementCategoryController::class, 'deleteCategory'])->name('announcement-category.delete')->middleware(AdminCan::of(AnnouncementCategoryPermissions::DELETE));
