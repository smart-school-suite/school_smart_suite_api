<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\SchoolEvent\SchoolEventCategoryPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SchoolEvent\SchoolEventTagController;

Route::post('/', [SchoolEventTagController::class, 'createEventTag'])->name('event-tag.create')->middleware(AdminCan::of(SchoolEventCategoryPermissions::CREATE));
Route::get('/', [SchoolEventTagController::class, 'getEventTag'])->name('event-tag.index')->middleware(AdminCan::of(SchoolEventCategoryPermissions::VIEW));
Route::put('/{tagId}', [SchoolEventTagController::class, 'updateEventTag'])->name('event-tag.update')->middleware(AdminCan::of(SchoolEventCategoryPermissions::UPDATE));
Route::delete('/{tagId}', [SchoolEventTagController::class, 'deleteEventTag'])->name('event-tag.delete')->middleware(AdminCan::of(SchoolEventCategoryPermissions::DELETE));
