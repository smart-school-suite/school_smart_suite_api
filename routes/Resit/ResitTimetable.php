<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitTimetablePermissions;
use App\Http\Controllers\ResitTimetable\ResitExamTimetable;
use Illuminate\Support\Facades\Route;

Route::get('/specialties/{specialtyId}/resit-exam/{examId}/timetable', [ResitExamTimetable::class, 'getResitsBySpecialty'])
->name('specialties.resit-exams.timetable')
->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));

Route::post('/resit-exam/{resitExamId}/timetable', [ResitExamTimetable::class, 'createResitTimetable'])
->name('resit-exams.timetable.store')
->middleware(AdminCan::of(ResitTimetablePermissions::CREATE));

Route::get('/resit-exam/{resitExamId}/courses', [ResitExamTimetable::class, 'getResitCoursesByExam'])
->name('resit-exams.courses.index')
->middleware(AdminCan::of(ResitTimetablePermissions::VIEW));


Route::delete('/resit-exam/{resitExamId}/timetable', [ResitExamTimetable::class, 'deleteResitTimetable'])
->name('resit-exams.timetable.destroy')
->middleware(AdminCan::of(ResitTimetablePermissions::DELETE));


Route::put('/resit-exam/{resitExamId}/timetable', [ResitExamTimetable::class, 'updateResitTimetable'])
->name('resit-exams.timetable.update')
->middleware(AdminCan::of(ResitTimetablePermissions::UPDATE));

Route::post('/auto-gen-timetable', [ResitExamTimetable::class, 'autoGenerateResitExamTimetable'])->name('auto-generate.resit-exam-timetable')->middleware(AdminCan::of(ResitTimetablePermissions::CREATE));

