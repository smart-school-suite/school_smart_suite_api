<?php

namespace App\Http\Controllers\Teacher;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teacher\SaveMarksRequest;
use App\Http\Requests\Teacher\SavePreferredTimesRequest;
use App\Models\Teacher;
use App\Services\Announcement\AnnouncementService;
use App\Services\ApiResponseService;
use App\Services\Course\TeacherCourses;
use App\Services\Exam\TeacherExams;
use App\Services\ExamEvaluation\TeacherMarks;
use App\Services\SchoolEvent\EventService;
use App\Services\SemesterTimetable\TeacherTimetable;
use App\Services\Teacher\TeacherPreferredTimes;
use App\Support\Teacher\BranchTag;
use Illuminate\Http\Request;

/**
 * What the teacher app shows the signed-in teacher. Always about them: no
 * endpoint here takes a teacher id. Every item says which school branch it
 * comes from ('school_branch'). Semesters, preferred times, courses and exams cover
 * all the teacher's branches; the rest is about the branch they are in.
 */
class TeacherAppController extends Controller
{
    /** GET semester-timetable/teacher/current */
    public function timetable(Request $request, TeacherTimetable $timetable)
    {
        return $this->ok('Teacher Timetable Fetched Successfully', $timetable->current($this->teacher($request)));
    }

    /** GET semester-timetable/teacher/schedule */
    public function schedule(Request $request, TeacherTimetable $timetable)
    {
        return $this->ok('Teacher Schedule Fetched Successfully', $timetable->schedule($this->teacher($request)));
    }

    /** GET school-semester/teacher/semesters */
    public function semesters(Request $request, TeacherPreferredTimes $preferred)
    {
        return $this->ok('Teacher Semesters Fetched Successfully', $preferred->semesters($this->teacher($request)));
    }

    /** GET school-semester/teacher/semesters/{schoolSemesterId}/preferred-times */
    public function preferredTimes(Request $request, TeacherPreferredTimes $preferred, string $schoolSemesterId)
    {
        return $this->ok('Preferred Times Fetched Successfully', $preferred->show($this->teacher($request), $schoolSemesterId));
    }

    /** PUT school-semester/teacher/semesters/{schoolSemesterId}/preferred-times */
    public function savePreferredTimes(SavePreferredTimesRequest $request, TeacherPreferredTimes $preferred, string $schoolSemesterId)
    {
        return $this->ok('Preferred Times Saved Successfully', $preferred->save($this->teacher($request), $schoolSemesterId, $request->validated('times')));
    }

    /** GET course/teacher/courses */
    public function courses(Request $request, TeacherCourses $courses)
    {
        return $this->ok('Teacher Courses Fetched Successfully', $courses->forTeacher($this->teacher($request)));
    }

    /** GET exam/teacher/exams */
    public function exams(Request $request, TeacherExams $exams)
    {
        return $this->ok('Teacher Exams Fetched Successfully', $exams->bySemester($this->teacher($request)));
    }

    /** GET exam/teacher/exams/{examId}/grades */
    public function examGrades(Request $request, TeacherExams $exams, string $examId)
    {
        return $this->ok('Grade Scale Fetched Successfully', $exams->grades($this->teacher($request), $examId));
    }

    /** GET exam/teacher/exams/{examId}/courses/{courseId}/marks */
    public function marks(Request $request, TeacherMarks $marks, string $examId, string $courseId)
    {
        return $this->ok('Marks Fetched Successfully', $marks->sheet($this->teacher($request), $examId, $courseId));
    }

    /** PUT exam/teacher/exams/{examId}/courses/{courseId}/marks */
    public function saveMarks(SaveMarksRequest $request, TeacherMarks $marks, string $examId, string $courseId)
    {
        return $this->ok('Marks Saved Successfully', $marks->save($this->teacher($request), $examId, $courseId, $request->validated('marks')));
    }

    /** GET exam-timetable/teacher/exam/{examId}/timetable */
    public function examTimetable(Request $request, TeacherExams $exams, string $examId)
    {
        return $this->ok('Exam Timetable Fetched Successfully', $exams->timetable($this->teacher($request), $examId, resit: false));
    }

    /** GET exam-timetable/teacher/resit/{resitExamId}/timetable */
    public function resitTimetable(Request $request, TeacherExams $exams, string $resitExamId)
    {
        return $this->ok('Resit Timetable Fetched Successfully', $exams->timetable($this->teacher($request), $resitExamId, resit: true));
    }

    /** GET announcement/teacher/announcements */
    public function announcements(Request $request, AnnouncementService $announcements)
    {
        $teacher = $this->teacher($request);
        $branch = BranchTag::for($teacher->school_branch_id);
        $rows = $announcements->getAllTeacherAnnouncements($this->school($request), $teacher)
            ->map(fn ($row) => [...$row->toArray(), 'school_branch' => $branch]);

        return $this->ok('Teacher Announcements Fetched Successfully', $rows);
    }

    /** POST announcement/teacher/announcements/{announcementId}/seen */
    public function markAnnouncementSeen(Request $request, AnnouncementService $announcements, string $announcementId)
    {
        return $this->ok('Announcement Marked As Seen', $announcements->markTeacherAnnouncementSeen($this->school($request), $this->teacher($request), $announcementId));
    }

    /** GET school-event/teacher/event-upcoming */
    public function upcomingEvents(Request $request, EventService $events)
    {
        $teacher = $this->teacher($request);
        $branch = BranchTag::for($teacher->school_branch_id);
        // The invitee's own events, whoever they are: a student or a teacher.
        $rows = $events->getStudentUpcomingEvents($this->school($request), $teacher)
            ->map(fn (array $event) => [...$event, 'school_branch' => $branch]);

        return $this->ok('Upcoming School Events Fetched Successfully', $rows);
    }

    /** GET school-event/teacher/events/{schoolEventId} */
    public function event(Request $request, EventService $events, string $schoolEventId)
    {
        $teacher = $this->teacher($request);
        $event = $events->getStudentEventDetails($this->school($request), $teacher, $schoolEventId);

        return $this->ok('School Event Details Fetched Successfully', [...$event, 'school_branch' => BranchTag::for($teacher->school_branch_id)]);
    }

    private function teacher(Request $request): Teacher
    {
        $user = $request->user();
        if (! $user instanceof Teacher) {
            throw new AppException('Only teachers can use the teacher app.', 403, 'Access Denied', 'Only teachers can see this.');
        }

        return $user;
    }

    private function school(Request $request): object
    {
        return $request->attributes->get('currentSchool');
    }

    private function ok(string $message, $data)
    {
        return ApiResponseService::success($message, $data, null, 200);
    }
}
