<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SchoolEvent\SchoolEventTagController;

Route::post('/', [SchoolEventTagController::class, 'createEventTag'])->name('event-tag.create')->middleware(AdminCan::platform());
Route::get('/', [SchoolEventTagController::class, 'getEventTag'])->name('event-tag.index')->middleware(AdminCan::anyone());
Route::put('/{tagId}', [SchoolEventTagController::class, 'updateEventTag'])->name('event-tag.update')->middleware(AdminCan::platform());
Route::delete('/{tagId}', [SchoolEventTagController::class, 'deleteEventTag'])->name('event-tag.delete')->middleware(AdminCan::platform());
