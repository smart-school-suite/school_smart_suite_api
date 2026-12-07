<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Timetable\TimetablePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SemesterTimetable\SemesterTimetableController;

Route::post('/generate', [SemesterTimetableController::class, 'generateTimetable'])->name('semesterTimetable.generate')->middleware(AdminCan::of(TimetablePermissions::CREATE));
Route::get('/version/{versionId}/status', [SemesterTimetableController::class, 'getTimetableStatus'])->name('semesterTimetable.status')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::get('/version/{versionId}/errors', [SemesterTimetableController::class, 'getErrors'])->name('semesterTimetable.errors')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::get('/version/{versionId}/slots', [SemesterTimetableController::class, 'getTimetableSlots'])->name('semesterTimetable.slots')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::get('/version/{versionId}/payload', [SemesterTimetableController::class, 'getTimetableRequestPayload'])->name('semesterTimetable.payload')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::get('/version/{versionId}/parsed-diagnostics', [SemesterTimetableController::class, 'getParsedDiagnostics'])->name('parsedDiagnostics.get')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::get('/version/{versionId}/raw-diagnostics', [SemesterTimetableController::class, 'getRawDiagnostics'])->name('rawDiagnostic.get')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::get('/version/{versionId}/solutions', [SemesterTimetableController::class, 'getTimetableSolutions'])->name('semesterTimetable.solutions')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('/version/{versionId}/solutions/apply', [SemesterTimetableController::class, 'applySolutions'])->name('semesterTimetable.solutions.apply')->middleware(AdminCan::of(TimetablePermissions::UPDATE));
Route::post('/create/active', [SemesterTimetableController::class, 'createActiveSemesterTimetable'])->name('semesterTimetable.active.create')->middleware(AdminCan::of(TimetablePermissions::CREATE));
Route::post('/version/{versionId}/activate', [SemesterTimetableController::class, 'activateTimetableVersion'])->name('semesterTimetable.version.activate')->middleware(AdminCan::of(TimetablePermissions::UPDATE));
Route::get('/version/{versionId}/activation-check', [SemesterTimetableController::class, 'checkTimetableActivation'])->name('semesterTimetable.version.activationCheck')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::get('/school-semester/{schoolSemesterId}/active-timetable', [SemesterTimetableController::class, 'getActiveTimetable'])->name('semesterTimetable.active.get')->middleware(AdminCan::of(TimetablePermissions::VIEW));
Route::post('/test/test/preference-engine', [SemesterTimetableController::class, 'generateTimetableWithPreference'])->name('semesterTimetable.test.preference')->middleware(AdminCan::of(TimetablePermissions::CREATE));
