<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Announcement\AnnouncementPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Stats\AnnouncementStatController;
use App\Http\Controllers\Announcement\AnnouncementController;
Route::get('/stat/{year}', [AnnouncementStatController::class, 'getAnnouncementStatService'])->name('announcement.stat')->middleware(AdminCan::of(AnnouncementPermissions::VIEW));
Route::post('/create',  [AnnouncementController::class, 'createAnnoucement'])->name('announcement.create')->middleware(AdminCan::of(AnnouncementPermissions::CREATE));
Route::get('/{status}', [AnnouncementController::class, 'getAnnouncementByState'])->name('announcement.status.get')->middleware(AdminCan::of(AnnouncementPermissions::VIEW));
Route::put('/update-content/{announcementId}', [AnnouncementController::class, 'updateAnnouncementContent'])->name('announcement.update.content')->middleware(AdminCan::of(AnnouncementPermissions::UPDATE));
Route::delete('/delete/{announcementId}', [AnnouncementController::class, 'deleteAnnouncement'])->name('announcement.delete')->middleware(AdminCan::of(AnnouncementPermissions::DELETE));
Route::get('/details/{announcementId}', [AnnouncementController::class, 'getAnnouncementDetails'])->name('announcement.get.details')->middleware(AdminCan::of(AnnouncementPermissions::VIEW));
Route::get('engagement-stats/{announcementId}', [AnnouncementController::class, 'getAnnouncementEngagementOverview'])->name('get.anouncement.engagement.stats')->middleware(AdminCan::of(AnnouncementPermissions::VIEW));
Route::get('read-uread/list/{announcementId}', [AnnouncementController::class, 'getAnnouncementReadUnreadList'])->name('get.announcement.read.unread.list')->middleware(AdminCan::of(AnnouncementPermissions::VIEW));
Route::put('/daft/update', [AnnouncementController::class, 'updateAnnouncementDraft'])->name("draft.announcement.update")->middleware(AdminCan::of(AnnouncementPermissions::UPDATE));
Route::get('/student/announcements', [AnnouncementController::class, 'getAllStudentAnnouncement'])->name('student.announcements.get')->middleware(AdminCan::of(AnnouncementPermissions::VIEW));
Route::get('/student/announcements/label/{labelId}', [AnnouncementController::class, 'getAllStudentAnnouncementLabelId'])->name('student.announcements.label.get')->middleware(AdminCan::of(AnnouncementPermissions::VIEW));
Route::get('/stats/summary', [AnnouncementController::class, 'getAnnouncementSummary'])->name('announcement.summary')->middleware(AdminCan::of(AnnouncementPermissions::VIEW));
