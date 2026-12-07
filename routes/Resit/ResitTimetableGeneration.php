<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitTimetablePermissions;
use App\Http\Controllers\ResitTimetable\ResitTimetableGenerationController as Resit;
use Illuminate\Support\Facades\Route;

// Automatic generation of resit timetables, following the exam timetable flow.
// Prefix: /api/v1/resit-timetable-generation

Route::get('/constraints', [Resit::class, 'getConstraints'])->name('resitTimetable.constraints')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::get('/resit-exam/{resitExamId}/scheduling-data', [Resit::class, 'getSchedulingData'])->name('resitTimetable.schedulingData')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));

Route::post('/generate', [Resit::class, 'generateTimetable'])->name('resitTimetable.generate')->middleware(AdminCan::of(ResitTimetablePermissions::CREATE));
Route::get('/version/{versionId}/status', [Resit::class, 'getTimetableStatus'])->name('resitTimetable.status')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::get('/version/{versionId}/errors', [Resit::class, 'getErrors'])->name('resitTimetable.errors')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::get('/version/{versionId}/slots', [Resit::class, 'getTimetableSlots'])->name('resitTimetable.slots')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::get('/version/{versionId}/payload', [Resit::class, 'getTimetableRequestPayload'])->name('resitTimetable.payload')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::get('/version/{versionId}/raw-diagnostics', [Resit::class, 'getRawDiagnostics'])->name('resitTimetable.rawDiagnostics')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::get('/version/{versionId}/solutions', [Resit::class, 'getTimetableSolutions'])->name('resitTimetable.solutions')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::post('/version/{versionId}/solutions/apply', [Resit::class, 'applySolutions'])->name('resitTimetable.solutions.apply')->middleware(AdminCan::of(ResitTimetablePermissions::UPDATE));
Route::post('/version/{versionId}/activate', [Resit::class, 'activateTimetableVersion'])->name('resitTimetable.version.activate')->middleware(AdminCan::of(ResitTimetablePermissions::UPDATE));
Route::get('/version/{versionId}/activation-check', [Resit::class, 'checkTimetableActivation'])->name('resitTimetable.version.activationCheck')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::delete('/version/{versionId}', [Resit::class, 'deleteVersion'])->name('resitTimetable.version.delete')->middleware(AdminCan::of(ResitTimetablePermissions::DELETE));
Route::post('/version', [Resit::class, 'createVersion'])->name('resitTimetable.version.create')->middleware(AdminCan::of(ResitTimetablePermissions::CREATE));
Route::get('/resit-exam/{resitExamId}/versions', [Resit::class, 'getVersions'])->name('resitTimetable.versions')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::get('/resit-exam/{resitExamId}/active-timetable', [Resit::class, 'getActiveTimetable'])->name('resitTimetable.active.get')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));

Route::post('/invigilators/assign', [Resit::class, 'assignInvigilators'])->name('resitTimetable.invigilators.assign')->middleware(AdminCan::of(ResitTimetablePermissions::UPDATE));
Route::post('/invigilators/remove', [Resit::class, 'removeInvigilators'])->name('resitTimetable.invigilators.remove')->middleware(AdminCan::of(ResitTimetablePermissions::UPDATE));
Route::get('/resit-exam/{resitExamId}/invigilators', [Resit::class, 'getInvigilators'])->name('resitTimetable.invigilators')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
Route::get('/resit-exam/{resitExamId}/invigilators/potential', [Resit::class, 'getPotentialInvigilators'])->name('resitTimetable.invigilators.potential')->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));
