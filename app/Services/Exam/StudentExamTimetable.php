<?php

namespace App\Services\Exam;

use App\Exceptions\AppException;
use App\Models\Course\CourseSpecialty;
use App\Models\Exam\Exam;
use App\Models\ExamTimetable\ExamTimetableSlot;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * A student's exam timetables and Form B, as the student app shows them.
 *
 *  - forExam():  one exam's published timetable, each paper with its hall
 *                (the hall seating the student's specialty) and invigilators.
 *  - current():  the timetable Home shows in place of the class timetable:
 *                the exam under way, or else the next one with a timetable.
 *                The app swaps it in from the first exam day until the last
 *                paper ends.
 *  - formB():    the student's details and the courses they write, for the
 *                Form B the app turns into a PDF.
 *
 * A student only sees their own exams (see StudentExams): those of their
 * current academic year and any they are a candidate for.
 */
class StudentExamTimetable
{
    private const EXAM_RELATIONS = ['examType.semesters', 'schoolYear.specialty.level', 'schoolYear.systemAcademicYear'];

    public function __construct(private StudentExams $exams) {}

    public function forExam(object $currentSchool, string $studentId, string $examId): array
    {
        $student = $this->student($currentSchool, $studentId);
        $exam = $this->exam($student, $examId);

        return $this->timetable($exam, $student);
    }

    /** The timetable to show on Home now or next, or null when no exam is coming. */
    public function current(object $currentSchool, string $studentId): ?array
    {
        $student = $this->student($currentSchool, $studentId);
        $now = Carbon::now();

        $examIds = $this->exams->examIdsFor($student);
        // Each exam's last paper, so finished exams drop out without loading them.
        $ends = ExamTimetableSlot::whereIn('exam_id', $examIds)
            ->get(['exam_id', 'date', 'start_time', 'end_time'])
            ->groupBy('exam_id')
            ->map(fn (Collection $slots) => [
                'first' => $slots->min(fn ($s) => $this->moment($s, 'start_time')),
                'last' => $slots->max(fn ($s) => $this->moment($s, 'end_time')),
            ])
            ->filter(fn ($span) => $span['last'] > $now)
            ->sortBy('first');

        $examId = $ends->keys()->first();
        if ($examId === null) {
            return null;
        }

        return $this->timetable($this->exam($student, (string) $examId), $student);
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
        $invigilators = $halls
            ->flatMap(fn ($session) => $session->invigilators)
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

    private function examSummary(Exam $exam): array
    {
        $type = $exam->examType;
        $specialty = $exam->schoolYear?->specialty;

        return [
            'exam_id' => $exam->id,
            'exam_name' => $type?->exam_name ?? 'Exam',
            'exam_kind' => $type?->type,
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
    private function clock(ExamTimetableSlot $slot, string $column): string
    {
        $raw = (string) $slot->getRawOriginal($column);

        return preg_match('/(\d{1,2}):(\d{2})/', $raw, $m) ? sprintf('%02d:%s', $m[1], $m[2]) : '00:00';
    }

    private function moment(ExamTimetableSlot $slot, string $column): Carbon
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
