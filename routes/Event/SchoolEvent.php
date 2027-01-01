<?php

use App\Http\Controllers\Teacher\TeacherAppController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SchoolEvent\SchoolEventController;


Route::post('/create', [SchoolEventController::class, 'createSchoolEvent'])
    ->name('school-event.store');
Route::get('/', [SchoolEventController::class, 'getSchoolEvents'])->name("get.school-events");
Route::get('/status/{status}', [SchoolEventController::class, 'getSchoolEventsByStatus'])->name("get.school-events.by.status");
Route::get('/stats/summary', [SchoolEventController::class, 'getSchoolEventSummary'])->name("school-event.summary");
Route::post('/{schoolEventId}/like', [SchoolEventController::class, 'likeSchoolEvent'])->name("like.school.event");
Route::get('/event-category/{eventCategoryId}', [SchoolEventController::class, 'getSchoolEventByCategory'])->name('get.school.events.by.category');
Route::get('/expired', [SchoolEventController::class, 'getExpiredSchoolEvents'])->name("get.expired.school-events");
Route::patch('/update/content/{schoolEventId}', [SchoolEventController::class, 'updateSchoolEventContent'])->name("school-event.update");
Route::post('/update/content/{schoolEventId}', [SchoolEventController::class, 'updateSchoolEventContent'])->name("school-event.update.multipart");
Route::post('/{schoolEventId}/images', [SchoolEventController::class, 'uploadSchoolEventImages'])->name("school-event.images.upload");
Route::delete('/{schoolEventId}/images', [SchoolEventController::class, 'removeSchoolEventImages'])->name("school-event.images.remove");
Route::delete('/{eventCategoryId}', [SchoolEventController::class, 'deleteSchoolEventContent'])->name("school-event.delete");
Route::patch('/draft/update', [SchoolEventController::class, 'updateDraftSchoolEvent'])->name('school-event.draft.status.update');
Route::get('details/{eventCategoryId}', [SchoolEventController::class, 'getSchoolEventDetails'])->name("school-event.details");
Route::get('/expired/event-category/{eventCategoryId}', [SchoolEventController::class, 'getExpiredSchoolEventsByCategory'])->name("get.expired.school.events.by.category");
Route::get('/scheduled/event-category/{eventCategoryId}', [SchoolEventController::class, 'getScheduledSchoolEventsByCategory'])->name("get.scheduled.school.events.by.category");
Route::get('/scheduled', [SchoolEventController::class, 'getScheduledSchoolEvents'])->name("get.scheduled.school.events");
Route::get('/draft', [SchoolEventController::class, 'getDraftSchoolEvents'])->name("get.draft.school-events");
Route::get('/draft/event-category/{eventCategoryId}', [SchoolEventController::class, 'getDraftSchoolEventsByCategory'])->name("get.draft.school.events.by.category");
Route::get('/student/event-upcoming', [SchoolEventController::class, 'getStudentUpcomingSchoolEvents'])->name("get.upcoming.school.events");
Route::get('/student/events/{schoolEventId}', [SchoolEventController::class, 'getStudentSchoolEventDetails'])->name("get.student.school.event.details");
Route::get('/teacher/event-upcoming', [TeacherAppController::class, 'upcomingEvents'])->name('teacher.events.upcoming');
Route::get('/teacher/events/{schoolEventId}', [TeacherAppController::class, 'event'])->name('teacher.events.show');
