<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\SchoolEvent\SchoolEventPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SchoolEvent\SchoolEventController;


Route::post('/create', [SchoolEventController::class, 'createSchoolEvent'])
    ->name('school-event.store')
    ->middleware(AdminCan::of(SchoolEventPermissions::CREATE));
Route::get('/', [SchoolEventController::class, 'getSchoolEvents'])->name("get.school-events")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::get('/status/{status}', [SchoolEventController::class, 'getSchoolEventsByStatus'])->name("get.school-events.by.status")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::get('/stats/summary', [SchoolEventController::class, 'getSchoolEventSummary'])->name("school-event.summary")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::post('/{schoolEventId}/like', [SchoolEventController::class, 'likeSchoolEvent'])->name("like.school.event")->middleware(AdminCan::anyone());
Route::get('/event-category/{eventCategoryId}', [SchoolEventController::class, 'getSchoolEventByCategory'])->name('get.school.events.by.category')->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::get('/expired', [SchoolEventController::class, 'getExpiredSchoolEvents'])->name("get.expired.school-events")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::patch('/update/content/{schoolEventId}', [SchoolEventController::class, 'updateSchoolEventContent'])->name("school-event.update")->middleware(AdminCan::of(SchoolEventPermissions::UPDATE));
Route::post('/update/content/{schoolEventId}', [SchoolEventController::class, 'updateSchoolEventContent'])->name("school-event.update.multipart")->middleware(AdminCan::of(SchoolEventPermissions::UPDATE));
Route::post('/{schoolEventId}/images', [SchoolEventController::class, 'uploadSchoolEventImages'])->name("school-event.images.upload")->middleware(AdminCan::of(SchoolEventPermissions::UPDATE));
Route::delete('/{schoolEventId}/images', [SchoolEventController::class, 'removeSchoolEventImages'])->name("school-event.images.remove")->middleware(AdminCan::of(SchoolEventPermissions::UPDATE));
Route::delete('/{eventCategoryId}', [SchoolEventController::class, 'deleteSchoolEventContent'])->name("school-event.delete")->middleware(AdminCan::of(SchoolEventPermissions::DELETE));
Route::patch('/draft/update', [SchoolEventController::class, 'updateDraftSchoolEvent'])->name('school-event.draft.status.update')->middleware(AdminCan::of(SchoolEventPermissions::UPDATE));
Route::get('details/{eventCategoryId}', [SchoolEventController::class, 'getSchoolEventDetails'])->name("school-event.details")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::get('/expired/event-category/{eventCategoryId}', [SchoolEventController::class, 'getExpiredSchoolEventsByCategory'])->name("get.expired.school.events.by.category")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::get('/scheduled/event-category/{eventCategoryId}', [SchoolEventController::class, 'getScheduledSchoolEventsByCategory'])->name("get.scheduled.school.events.by.category")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::get('/scheduled', [SchoolEventController::class, 'getScheduledSchoolEvents'])->name("get.scheduled.school.events")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::get('/draft', [SchoolEventController::class, 'getDraftSchoolEvents'])->name("get.draft.school-events")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::get('/draft/event-category/{eventCategoryId}', [SchoolEventController::class, 'getDraftSchoolEventsByCategory'])->name("get.draft.school.events.by.category")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
Route::get('/student/event-upcoming', [SchoolEventController::class, 'getStudentUpcomingSchoolEvents'])->name("get.upcoming.school.events")->middleware(AdminCan::of(SchoolEventPermissions::VIEW));
