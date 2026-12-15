<?php

namespace App\Services\Exam;

use App\Exceptions\AppException;
use App\Models\Course\CourseSpecialty;
use App\Models\Exam\Exam;
use App\Models\ExamTimetable\ExamTimetableSlot;
use App\Models\ResitCandidates as ResitCandidate;
use App\Models\ResitExam;
use App\Models\Resitexamtimetable;
use App\Models\Student;
use App\Services\ResitTimetable\Support\ResitCandidates;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A student's exam timetables and Form B, as the student app shows them.
 *
 *  - forExam():  one exam's published timetable, each paper with its hall
 *                (the hall seating the student's specialty) and invigilators.
 *  - forResit(): a resit exam's timetable, only the papers of the courses
 *                the student resits, with their halls and invigilators.
 *  - current():  the timetable Home shows in place of the class timetable:
 *                the exam or resit under way, or else the next one with a
 *                timetable.
 *                The app swaps it in from the first exam day until the last
 *                paper ends.
 *  - formB():    the student's details and the courses they write, for the
 *                Form B the app turns into a PDF.
 *
 * A student only sees their own exams (see StudentExams): those of their
 * current academic year and any they are a candidate for, and the resit
 * exams they are a candidate for.
 */
class StudentExamTimetable
{
    private const EXAM_RELATIONS = ['examType.semesters', 'schoolYear.specialty.level', 'schoolYear.systemAcademicYear'];

    public function __construct(private StudentExams $exams, private ResitCandidates $resitCandidates) {}

    public function forExam(object $currentSchool, string $studentId, string $examId): array
    {
        $student = $this->student($currentSchool, $studentId);
        $exam = $this->exam($student, $examId);

        return $this->timetable($exam, $student);
    }

    public function forResit(object $currentSchool, string $studentId, string $resitExamId): array
    {
        $student = $this->student($currentSchool, $studentId);

        return $this->resitTimetable($this->resit($student, $resitExamId), $student);
    }

    /** The timetable to show on Home now or next, or null when no exam is coming. */
    public function current(object $currentSchool, string $studentId): ?array
    {
        $student = $this->student($currentSchool, $studentId);
        $now = Carbon::now();

        $examIds = $this->exams->examIdsFor($student);
        $resitIds = $this->resitIdsFor($student);
        $span = fn (Collection $slots) => [
            'first' => $slots->min(fn ($s) => $this->moment($s, 'start_time')),
            'last' => $slots->max(fn ($s) => $this->moment($s, 'end_time')),
        ];
        // Each exam's first and last paper, so finished exams drop out
        // without loading them; a resit only counts the student's papers.
        $exams = ExamTimetableSlot::whereIn('exam_id', $examIds)
            ->get(['exam_id', 'date', 'start_time', 'end_time'])
            ->groupBy('exam_id')
            ->map(fn (Collection $slots, $id) => ['kind' => 'exam', 'id' => (string) $id, ...$span($slots)]);
        $resits = $resitIds->isEmpty() ? collect() : Resitexamtimetable::whereIn('resit_exam_id', $resitIds)
            ->get(['resit_exam_id', 'course_id', 'date', 'start_time', 'end_time'])
            ->groupBy('resit_exam_id')
            ->map(function (Collection $slots, $id) use ($student, $span) {
                $courses = $this->resitCourseIds(ResitExam::find($id), $student);
                $mine = $courses ? $slots->whereIn('course_id', $courses) : $slots;

                return $mine->isEmpty() ? null : ['kind' => 'resit', 'id' => (string) $id, ...$span($mine)];
            })
            ->filter();

        $next = $exams->values()->concat($resits->values())
            ->filter(fn ($s) => $s['last'] > $now)
            ->sortBy('first')
            ->first();

        if ($next === null) {
            return null;
        }

        return $next['kind'] === 'resit'
            ? $this->resitTimetable($this->resit($student, $next['id']), $student)
            : $this->timetable($this->exam($student, $next['id']), $student);
    }

    public function formB(object $currentSchool, string $studentId, string $examId): array
    {
        $student = $this->student($currentSchool, $studentId)
            ->load(['gender', 'studentBatch', 'specialty.level', 'specialty.department', 'schoolbranches.school', 'schoolAcademicYear.systemAcademicYear']);
        $exam = $this->exam($student, $examId);
        $specialtyId = $exam->schoolYear?->specialty_id;
        $semesterId = $exam->examType?->semester_id;

        // The exam's courses: the specialty's active courses of the exam's
        // semester (joint courses included), as the timetable is built from.
        $courses = $specialtyId
            ? CourseSpecialty::where('school_branch_id', $student->school_branch_id)
                ->where('specialty_id', $specialtyId)
                ->whereHas('course', fn ($q) => $q->when($semesterId, fn ($q) => $q->where('semester_id', $semesterId)))
                ->with('course')
                ->get()
                ->pluck('course')
                ->filter(fn ($course) => $course && ($course->status ?? 'active') === 'active')
                ->unique('id')
            : collect();

        // When the timetable is out, each course also says when it is written.
        $papers = $this->slots($exam)->keyBy('course_id');

        $rows = $courses
            ->map(fn ($course) => [
                'course_id' => $course->id,
                'course_code' => $course->course_code,
                'course_title' => $course->course_title,
                'course_credit' => (int) ($course->credit ?? 0),
                'date' => $papers->get($course->id)?->date?->format('Y-m-d'),
                'start_time' => $papers->has($course->id) ? $this->clock($papers->get($course->id), 'start_time') : null,
                'end_time' => $papers->has($course->id) ? $this->clock($papers->get($course->id), 'end_time') : null,
            ])
            ->sortBy(fn ($row) => [$row['course_code'] ?? '', $row['course_title'] ?? ''])
            ->values();

        $branch = $student->schoolbranches;

        return [
            'student' => [
                'id' => $student->id,
                'name' => $student->name,
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'username' => $student->username,
                'email' => $student->email,
                'phone' => $student->phone,
                'date_of_birth' => $student->DOB ? Carbon::parse($student->DOB)->format('Y-m-d') : null,
                'gender' => $student->gender?->name,
                'specialty' => $student->specialty?->specialty_name,
                'level' => $student->specialty?->level?->name,
                'department' => $student->specialty?->department?->department_name,
                'batch' => $student->studentBatch?->name,
                'academic_year' => $student->schoolAcademicYear?->systemAcademicYear?->name,
            ],
            'school' => [
                'name' => $branch?->school?->name,
                'branch' => $branch?->name,
                'address' => collect([$branch?->address, $branch?->city])->filter()->implode(', ') ?: null,
                'phone' => $branch?->phone_one,
                'email' => $branch?->email,
            ],
            'exam' => $this->examSummary($exam),
            'courses' => $rows->all(),
            'total_credit' => $rows->sum('course_credit'),
            'generated_at' => Carbon::now()->toIso8601String(),
        ];
    }

    private function timetable(Exam $exam, Student $student): array
    {
        $slots = $this->slots($exam, withSessions: true);

        return [
            'exam' => $this->examSummary($exam),
            'slots' => $slots->map(fn (ExamTimetableSlot $slot) => $this->slot($slot, $student))->values()->all(),
        ];
    }

    private function slot(ExamTimetableSlot $slot, Student $student): array
    {
        // The halls seating the student's specialty; every hall of the paper
        // when none is marked for it.
        $sessions = $slot->examSessionHall;
        $mine = $sessions->where('specialty_id', $student->specialty_id);
        $halls = ($mine->isNotEmpty() ? $mine : $sessions)->values();

        return $this->paper($slot, $halls, $halls->flatMap(fn ($session) => $session->invigilators));
    }

    /** One paper as the app shows it: course, date, times, halls and invigilators. */
    private function paper(Model $slot, Collection $halls, Collection $sessionInvigilators): array
    {
        $invigilators = $sessionInvigilators
            ->map(fn ($s) => $s->invigilator?->invigilatable)
            ->filter()
            ->unique(fn ($person) => $person::class.$person->getKey())
            ->map(fn ($person) => [
                'id' => $person->getKey(),
                'name' => $person->name ?? trim(($person->first_name ?? '').' '.($person->last_name ?? '')),
            ])
            ->values();
        $course = $slot->course;

        return [
            'id' => $slot->id,
            'course_id' => $slot->course_id,
            'course_title' => $course?->course_title,
            'course_code' => $course?->course_code,
            'course_credit' => (int) ($course?->credit ?? 0),
            'date' => $slot->date?->format('Y-m-d'),
            'start_time' => $this->clock($slot, 'start_time'),
            'end_time' => $this->clock($slot, 'end_time'),
            'halls' => $halls->map(fn ($session) => $session->hall?->name)->filter()->unique()->values()->all(),
            'invigilators' => $invigilators->all(),
        ];
    }

    private function slots(Exam $exam, bool $withSessions = false): Collection
    {
        return ExamTimetableSlot::where('exam_id', $exam->id)
            ->where('school_branch_id', $exam->school_branch_id)
            ->with($withSessions ? ['course', 'examSessionHall.hall', 'examSessionHall.invigilators.invigilator.invigilatable'] : ['course'])
            ->get()
            ->sortBy(fn (ExamTimetableSlot $s) => $s->date?->format('Y-m-d').' '.$this->clock($s, 'start_time'))
            ->values();
    }

    private function resitTimetable(ResitExam $resit, Student $student): array
    {
        $courses = $this->resitCourseIds($resit, $student);
        $slots = Resitexamtimetable::where('resit_exam_id', $resit->id)
            ->where('school_branch_id', $resit->school_branch_id)
            ->when($courses, fn ($q) => $q->whereIn('course_id', $courses))
            ->with(['course', 'sessionHalls.hall', 'sessionHalls.invigilators.invigilator.invigilatable'])
            ->get()
            ->sortBy(fn (Resitexamtimetable $s) => $s->date?->format('Y-m-d').' '.$this->clock($s, 'start_time'))
            ->values();

        return [
            'exam' => $this->examSummary($resit),
            'slots' => $slots->map(function (Resitexamtimetable $slot) {
                $halls = $slot->sessionHalls;

                return $this->paper($slot, $halls, $halls->flatMap(fn ($session) => $session->invigilators));
            })->values()->all(),
        ];
    }

    /**
     * The courses the student resits in this resit exam, or null when none
     * are on record (then every paper of the resit is shown).
     */
    private function resitCourseIds(?ResitExam $resit, Student $student): ?array
    {
        if (! $resit) {
            return null;
        }
        $ids = $this->resitCandidates->rows($resit->school_branch_id, $resit)
            ->where('student_id', $student->id)
            ->pluck('course_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();

        return $ids ?: null;
    }

    private function resitIdsFor(Student $student): Collection
    {
        return ResitCandidate::where('school_branch_id', $student->school_branch_id)
            ->where('student_id', $student->id)
            ->pluck('resit_exam_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();
    }

    private function resit(Student $student, string $resitExamId): ResitExam
    {
        if (! $this->resitIdsFor($student)->contains($resitExamId)) {
            throw new AppException(
                'Resit Not Found',
                404,
                'Resit Not Found',
                "We couldn't find this resit among your resits.",
            );
        }

        return ResitExam::with(self::EXAM_RELATIONS)->findOrFail($resitExamId);
    }

    private function examSummary(Exam|ResitExam $exam): array
    {
        $type = $exam->examType;
        $specialty = $exam->schoolYear?->specialty;

        return [
            'exam_id' => $exam->id,
            'exam_name' => $type?->exam_name ?? 'Exam',
            'exam_kind' => $exam instanceof ResitExam ? 'resit' : $type?->type,
            'semester' => $type?->semesters?->name,
            'semester_id' => $type?->semester_id,
            'specialty_name' => $specialty?->specialty_name,
            'level_name' => $specialty?->level?->name,
            'academic_year' => $exam->schoolYear?->systemAcademicYear?->name,
            'start_date' => $exam->start_date ? Carbon::parse($exam->start_date)->format('Y-m-d') : null,
            'end_date' => $exam->end_date ? Carbon::parse($exam->end_date)->format('Y-m-d') : null,
        ];
    }

    /** "HH:MM" from the column as stored ("08:00", "08:00:00" or a full datetime). */
    private function clock(Model $slot, string $column): string
    {
        $raw = (string) $slot->getRawOriginal($column);

        return preg_match('/(\d{1,2}):(\d{2})/', $raw, $m) ? sprintf('%02d:%s', $m[1], $m[2]) : '00:00';
    }

    private function moment(Model $slot, string $column): Carbon
    {
        return Carbon::parse($slot->date->format('Y-m-d').' '.$this->clock($slot, $column));
    }

    private function exam(Student $student, string $examId): Exam
    {
        if (! $this->exams->examIdsFor($student)->contains($examId)) {
            throw new AppException(
                'Exam Not Found',
                404,
                'Exam Not Found',
                "We couldn't find this exam among your exams.",
            );
        }

        return Exam::with(self::EXAM_RELATIONS)->findOrFail($examId);
    }

    private function student(object $currentSchool, string $studentId): Student
    {
        $auth = request()->user();
        if ($auth instanceof Student && (string) $auth->getKey() !== $studentId) {
            throw new AppException(
                'Not Your Timetable',
                403,
                'Access Denied',
                'You can only see your own exams.',
            );
        }

        return Student::where('school_branch_id', $currentSchool->id)->find($studentId)
            ?? throw new AppException(
                'Student Not Found',
                404,
                'Student Not Found',
                "The student ID {$studentId} could not be found in this school branch.",
            );
    }
}
