<?php

namespace App\Services\Resit;

use App\Models\Course\CourseSpecialty;
use App\Models\Exam\Exam;
use App\Models\Examtype;
use App\Models\ResitCandidates;
use App\Models\ResitExam;
use App\Models\ResitExamRef;
use App\Models\SchoolSemester;
use App\Models\Studentresit;
use App\Services\ResitJointCourse\ResitJointCourseSync;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Creates and keeps up to date the resit exam an evaluated exam leads to,
 * following the school's resit timing (ResitScheduleResolver):
 *
 *  - end of semester: the resit of the exam's semester (First Semester
 *    Resit, Second Semester Resit), with the courses of that semester.
 *  - end of year: one End of Year Resit for the academic year, with the
 *    courses of every semester. It waits until the exam of the year's last
 *    semester exists and every exam of the year has been evaluated, so it
 *    is created after the second semester exam has been evaluated.
 *    Courses already given a semester resit of the same academic year (the
 *    timing was changed during the year) stay in that resit.
 *
 * Candidates are the students with an outstanding resit in those courses;
 * the referenced exams are the exams they failed them in. When nobody has
 * an outstanding resit any more, the resit exam is removed.
 */
class ResitExamBuilder
{
    public const END_OF_YEAR_PROGRAM = 'EYR';

    public function __construct(private ResitScheduleResolver $schedule) {}

    /** @return ResitExam|null the resit exam after the sync, null when there is none */
    public function syncForExam(string $schoolBranchId, string $examId): ?ResitExam
    {
        $exam = Exam::where('school_branch_id', $schoolBranchId)
            ->with(['schoolYear.specialty', 'examType.semesters'])
            ->find($examId);

        if (!$exam || !$exam->examType || $exam->examType->type !== 'exam' || !$exam->schoolYear?->specialty) {
            return null;
        }

        if ($this->schedule->isEndOfYear($schoolBranchId, $exam->school_year_id)) {
            return $this->syncEndOfYear($schoolBranchId, $exam);
        }

        return $this->syncEndOfSemester($schoolBranchId, $exam);
    }

    public static function endOfYearType(): ?Examtype
    {
        return Examtype::where('type', 'resit')->where('program_name', self::END_OF_YEAR_PROGRAM)->first();
    }

    public static function isEndOfYearType(?Examtype $type): bool
    {
        return $type !== null && $type->type === 'resit' && $type->program_name === self::END_OF_YEAR_PROGRAM;
    }

    private function syncEndOfSemester(string $schoolBranchId, Exam $exam): ?ResitExam
    {
        $resitType = Examtype::where('type', 'resit')
            ->where('semester', $exam->examType->semester)
            ->where('program_name', '!=', self::END_OF_YEAR_PROGRAM)
            ->first();

        if (!$resitType || !$exam->examType->semester_id) {
            return null;
        }

        return $this->sync($schoolBranchId, $exam, $resitType, [$exam->examType->semester_id], []);
    }

    private function syncEndOfYear(string $schoolBranchId, Exam $exam): ?ResitExam
    {
        $resitType = self::endOfYearType();

        if (!$resitType) {
            return null;
        }

        $yearExams = Exam::where('school_branch_id', $schoolBranchId)
            ->where('school_year_id', $exam->school_year_id)
            ->whereHas('examType', fn($query) => $query->where('type', 'exam'))
            ->with(['examType.semesters', 'examCandidate.examScores'])
            ->get();

        if (!$this->yearFullyEvaluated($schoolBranchId, $exam->school_year_id, $yearExams)) {
            return null;
        }

        $semesterIds = $yearExams->pluck('examType.semester_id')->filter()->unique()->values()->all();

        // Exams already given a semester resit this year keep their resit there.
        $coveredExamIds = ResitExamRef::where('school_branch_id', $schoolBranchId)
            ->whereHas('resitExam', fn($query) => $query
                ->where('school_year_id', $exam->school_year_id)
                ->where('exam_type_id', '!=', $resitType->id))
            ->pluck('exam_id')
            ->unique()
            ->all();

        return $this->sync($schoolBranchId, $exam, $resitType, $semesterIds, $coveredExamIds);
    }

    /**
     * The exam of the year's last semester exists, and every exam of the
     * year has candidates who all have their scores.
     */
    private function yearFullyEvaluated(string $schoolBranchId, string $schoolYearId, Collection $yearExams): bool
    {
        if ($yearExams->isEmpty()) {
            return false;
        }

        $lastSemesterId = $this->lastSemesterId($schoolBranchId, $schoolYearId, $yearExams);

        if (!$lastSemesterId || !$yearExams->contains(fn($exam) => $exam->examType?->semester_id === $lastSemesterId)) {
            return false;
        }

        return $yearExams->every(fn($exam) => $exam->examCandidate->isNotEmpty()
            && $exam->examCandidate->every(fn($candidate) => $candidate->examScores->isNotEmpty()));
    }

    /** The year's last semester: the highest of its semesters, else of the semesters its exams are for. */
    private function lastSemesterId(string $schoolBranchId, string $schoolYearId, Collection $yearExams): ?string
    {
        $last = SchoolSemester::where('school_branch_id', $schoolBranchId)
            ->where('school_year_id', $schoolYearId)
            ->with('semester')
            ->get()
            ->pluck('semester')
            ->filter()
            ->sortByDesc(fn($semester) => (int) $semester->count)
            ->first();

        if ($last) {
            return $last->id;
        }

        return $yearExams->pluck('examType.semesters')
            ->filter()
            ->sortByDesc(fn($semester) => (int) $semester->count)
            ->first()?->id;
    }

    private function sync(
        string $schoolBranchId,
        Exam $exam,
        Examtype $resitType,
        array $semesterIds,
        array $excludedExamIds
    ): ?ResitExam {
        $courseIds = CourseSpecialty::where('school_branch_id', $schoolBranchId)
            ->where('specialty_id', $exam->schoolYear->specialty->id)
            ->whereHas('course', fn($query) => $query->whereIn('semester_id', $semesterIds))
            ->pluck('course_id')
            ->unique()
            ->values();

        $activeResits = Studentresit::where('school_branch_id', $schoolBranchId)
            ->whereIn('course_id', $courseIds)
            ->whereNotNull('exam_id')
            ->when($excludedExamIds, fn($query) => $query->whereNotIn('exam_id', $excludedExamIds))
            ->get();

        $resitExam = DB::transaction(function () use ($schoolBranchId, $exam, $resitType, $activeResits) {
            $resitExam = ResitExam::where('school_branch_id', $schoolBranchId)
                ->where('school_year_id', $exam->school_year_id)
                ->where('exam_type_id', $resitType->id)
                ->first();

            if ($activeResits->isEmpty()) {
                if ($resitExam) {
                    ResitCandidates::where('resit_exam_id', $resitExam->id)->where('school_branch_id', $schoolBranchId)->delete();
                    ResitExamRef::where('resit_exam_id', $resitExam->id)->where('school_branch_id', $schoolBranchId)->delete();
                    $resitExam->delete();
                }

                return null;
            }

            $resitExam ??= ResitExam::create([
                'school_branch_id' => $schoolBranchId,
                'school_year_id' => $exam->school_year_id,
                'exam_type_id' => $resitType->id,
            ]);

            $studentIds = $activeResits->pluck('student_id')->unique()->values();

            ResitCandidates::where('resit_exam_id', $resitExam->id)
                ->where('school_branch_id', $schoolBranchId)
                ->whereNotIn('student_id', $studentIds)
                ->delete();

            foreach ($studentIds as $studentId) {
                ResitCandidates::firstOrCreate([
                    'resit_exam_id' => $resitExam->id,
                    'student_id' => $studentId,
                    'school_branch_id' => $schoolBranchId,
                ]);
            }

            $refExamIds = $activeResits->pluck('exam_id')->unique()->values();

            ResitExamRef::where('resit_exam_id', $resitExam->id)
                ->where('school_branch_id', $schoolBranchId)
                ->whereNotIn('exam_id', $refExamIds)
                ->delete();

            foreach ($refExamIds as $refExamId) {
                ResitExamRef::firstOrCreate([
                    'school_branch_id' => $schoolBranchId,
                    'exam_id' => $refExamId,
                    'resit_exam_id' => $resitExam->id,
                ]);
            }

            return $resitExam;
        });

        if ($resitExam) {
            // Courses other specialties resit too become joint resits.
            app(ResitJointCourseSync::class)->forResitExam($schoolBranchId, $resitExam->id);
        }

        return $resitExam;
    }
}
