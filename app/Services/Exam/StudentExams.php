<?php

namespace App\Services\Exam;

use App\Exceptions\AppException;
use App\Models\Exam\Exam;
use App\Models\Exam\ExamResultPublication;
use App\Models\ExamTimetable\ExamTimetableSlot;
use App\Models\ResitExam;
use App\Models\ResitResultPublication;
use App\Models\Resitexamtimetable;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The exams a student sits, as the student app lists them.
 *
 * A student has no level of their own and exams carry no specialty: an exam
 * belongs to a school academic year (one specialty, one year). So a
 * student's exams are those of their current academic year plus any exam
 * they are a candidate for (earlier years), and their resits are the resit
 * exams they are a candidate for.
 */
class StudentExams
{
    private const RELATIONS = ['examType.semesters', 'schoolYear.specialty.level'];

    /** Every exam of the student, grouped by semester. */
    public function bySemester(object $currentSchool, string $studentId): array
    {
        return $this->items($this->student($currentSchool, $studentId))
            ->groupBy('semester_id')
            ->map(fn(Collection $exams) => [
                'semester' => $exams->first()['semester'],
                'semesterId' => $exams->first()['semester_id'],
                'count' => $exams->first()['semester_count'],
                'exams' => $exams->map(fn($item) => $this->publicItem($item))->values()->all(),
            ])
            ->sortBy('count')
            ->map(fn($group) => array_diff_key($group, ['count' => true]))
            ->values()
            ->all();
    }

    /** The student's exams of one semester. */
    public function forSemester(object $currentSchool, string $studentId, string $semesterId): array
    {
        $exams = $this->items($this->student($currentSchool, $studentId))
            ->where('semester_id', $semesterId)
            ->values();

        return [
            'semester' => $exams->first()['semester'] ?? null,
            'semesterId' => $semesterId,
            'exams' => $exams->map(fn($item) => $this->publicItem($item))->all(),
        ];
    }

    /** The student's exams that have not ended yet, soonest first. */
    public function upcoming(object $currentSchool, string $studentId): Collection
    {
        $today = Carbon::today()->toDateString();

        return $this->items($this->student($currentSchool, $studentId))
            ->filter(fn($item) => $item['end_date'] !== null && $item['end_date'] >= $today)
            ->map(fn($item) => [
                'exam_id' => $item['exam_id'],
                'exam_name' => $item['exam_name'] ?? 'Upcoming Exam',
                'description' => $item['description'],
                'semester' => $item['semester'] ?? 'Unknown Semester',
                'start_date' => $item['start_date'],
                'end_date' => $item['end_date'],
                'timetable_published' => $item['timetable_created'],
            ])
            ->values();
    }

    /** The ids of the student's exams (not resits): the same exams items() lists. */
    public function examIdsFor(Student $student): Collection
    {
        return $this->examQuery($student)->pluck('id')->map(fn ($id) => (string) $id);
    }

    private function examQuery(Student $student)
    {
        return Exam::where('school_branch_id', $student->school_branch_id)
            ->where(function ($query) use ($student) {
                $query->whereHas('examCandidate', fn($q) => $q->where('student_id', $student->id));
                if ($student->school_academic_year_id) {
                    $query->orWhere('school_year_id', $student->school_academic_year_id);
                }
            });
    }

    private function student(object $currentSchool, string $studentId): Student
    {
        $student = Student::where('school_branch_id', $currentSchool->id)->find($studentId);

        if (!$student) {
            throw new AppException(
                "Student Not Found",
                404,
                "Student Retrieval Error",
                "The student ID {$studentId} could not be found in this school branch. Please verify the ID.",
                "/students"
            );
        }

        if (empty($student->specialty_id)) {
            throw new AppException(
                "Student Profile Incomplete",
                400,
                "Exam Matching Failed",
                "The student's specialty is missing, preventing exam lookup.",
                "/students/profile"
            );
        }

        return $student;
    }

    /** The student's exams and resit exams, sorted by start date. */
    private function items(Student $student): Collection
    {
        $exams = $this->examQuery($student)
            ->with(self::RELATIONS)
            ->get();

        $resits = ResitExam::where('school_branch_id', $student->school_branch_id)
            ->whereHas('resitCandidates', fn($q) => $q->where('student_id', $student->id))
            ->with(self::RELATIONS)
            ->get();

        $examIds = $exams->pluck('id');
        $resitIds = $resits->pluck('id');
        $now = now();

        $timetabled = ExamTimetableSlot::whereIn('exam_id', $examIds)->distinct()->pluck('exam_id')
            ->merge(Resitexamtimetable::whereIn('resit_exam_id', $resitIds)->distinct()->pluck('resit_exam_id'))
            ->flip();
        $released = ExamResultPublication::whereIn('exam_id', $examIds)->where('published_at', '<=', $now)->pluck('exam_id')
            ->merge(ResitResultPublication::whereIn('resit_exam_id', $resitIds)->where('published_at', '<=', $now)->pluck('resit_exam_id'))
            ->flip();

        return $exams->concat($resits)
            ->map(fn($exam) => $this->item($exam, $student, $timetabled->has($exam->id), $released->has($exam->id)))
            ->sortBy(fn($item) => $item['start_date'] ?? '9999-12-31')
            ->values();
    }

    private function item(Exam|ResitExam $exam, Student $student, bool $timetabled, bool $released): array
    {
        $type = $exam->examType;
        $specialty = $exam->schoolYear?->specialty;
        $name = $type?->exam_name;

        return [
            'exam_name' => $name,
            'exam_id' => $exam->id,
            'exam_kind' => $type?->type,
            'level_id' => $specialty?->level_id,
            'level_name' => $specialty?->level?->name,
            'specialty_id' => $specialty?->id,
            'specialty_name' => $specialty?->specialty_name,
            'description' => $type?->description,
            'exam_type_id' => $exam->exam_type_id,
            'student_batch_id' => $student->student_batch_id,
            'timetable_created' => $timetabled,
            'result_released' => $released,
            'start_date' => $exam->start_date?->toDateString(),
            'end_date' => $exam->end_date?->toDateString(),
            'result_message' => $released ? [
                'id' => "result-{$exam->id}",
                'title' => ($name ?? 'Exam') . ' Results Are Out',
                'body' => 'Well done on completing the exams! Your results are ready.',
            ] : null,
            // Used for grouping only.
            'semester_id' => $type?->semester_id,
            'semester' => $type?->semesters?->name,
            'semester_count' => $type?->semesters?->count ?? PHP_INT_MAX,
        ];
    }

    private function publicItem(array $item): array
    {
        return array_diff_key($item, array_flip(['semester_id', 'semester', 'semester_count']));
    }
}
