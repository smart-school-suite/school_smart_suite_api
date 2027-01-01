<?php

namespace App\Services\Student;

use App\Exceptions\AppException;
use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\Schoolbranches;
use App\Models\Specialty;
use App\Models\Student;
use App\Models\Student\StudentEnrollment;
use App\Models\Studentbatch;
use App\Services\Auth\Student\CreateStudentService;
use App\Services\TuitionFee\TuitionFeeGenerationService;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every change to where a student is enrolled goes through here.
 *
 * - enroll(): a student's first enrolment (registration, import).
 * - progress(): the student moves on in the same branch, to another
 *   specialty (promotion, reinstatement) or academic year. The enrolment
 *   ends as completed and a new one starts, so each enrolment keeps the
 *   year and specialty it was for.
 * - transfer(): the student moves to another branch of the same school.
 *
 * Nothing here rewrites a student's records: results, fees, candidates and
 * the rest carry the branch they were created in and stay there.
 *
 * `students` keeps the specialty, academic year and batch of the current
 * enrolment, which most of the application reads; they are only changed here
 * (and corrected in place by syncCurrent()).
 */
class StudentEnrollmentService
{
    public function __construct(private TuitionFeeGenerationService $tuitionFees) {}

    /**
     * The student's first enrolment. Refused while they have a current one:
     * a student already studying somewhere is transferred instead.
     */
    public function enroll(Student $student, string $branchId, string $specialtyId, ?string $academicYearId = null, ?CarbonInterface $at = null): StudentEnrollment
    {
        return DB::transaction(function () use ($student, $branchId, $specialtyId, $academicYearId, $at) {
            if (StudentEnrollment::where('current_student_id', $student->id)->lockForUpdate()->exists()) {
                throw new AppException(
                    'The student is already enrolled.',
                    409,
                    'Already Enrolled',
                    'This student is already enrolled in a school branch. Transfer them instead of enrolling them again.'
                );
            }

            $specialty = $this->specialtyIn($branchId, $specialtyId);
            $year = $academicYearId ? $this->academicYearFor($specialty, $academicYearId, $at ?? now()) : null;

            $enrollment = $this->open($student, $branchId, $specialty->id, $year?->id, $at ?? now());
            $this->mirror($student, $enrollment);

            return $enrollment;
        });
    }

    /**
     * The student moves on in their branch: to $specialtyId (promotion,
     * reinstatement) and/or to $academicYearId (the next academic year of
     * their specialty). The current enrolment is completed and a new one
     * starts, except when only its missing academic year becomes known,
     * which is filled in. A null academic year keeps the current one.
     */
    public function progress(Student $student, string $specialtyId, ?string $academicYearId = null): ?StudentEnrollment
    {
        return DB::transaction(function () use ($student, $specialtyId, $academicYearId) {
            $current = StudentEnrollment::where('current_student_id', $student->id)->lockForUpdate()->first();
            if (!$current) {
                // Not enrolled (any more): only the student's own columns follow, as before enrolments.
                $student->forceFill(array_filter(['specialty_id' => $specialtyId, 'school_academic_year_id' => $academicYearId]))->saveQuietly();

                return null;
            }

            $sameSpecialty = $current->specialty_id === $specialtyId;
            $sameYear = $academicYearId === null || $current->school_academic_year_id === $academicYearId;

            if ($sameSpecialty && $sameYear) {
                $enrollment = $current;
            } elseif ($sameSpecialty && $current->school_academic_year_id === null) {
                $current->update(['school_academic_year_id' => $academicYearId]);
                $enrollment = $current;
            } else {
                $now = now();
                $current->update(['enrollment_status' => StudentEnrollment::COMPLETED, 'ended_at' => $now]);
                $enrollment = $this->open($student, $current->school_branch_id, $specialtyId, $academicYearId, $now, $current->enrollment_status === StudentEnrollment::SUSPENDED ? StudentEnrollment::SUSPENDED : StudentEnrollment::ACTIVE);
            }

            $this->mirror($student, $enrollment);

            return $enrollment;
        });
    }

    /**
     * A student's specialty or academic year was corrected on `students`
     * (an admin edit): the current enrolment is corrected with it, in place.
     * A correction is not a change of enrolment, so no history is added.
     */
    public function syncCurrent(Student $student): void
    {
        StudentEnrollment::where('current_student_id', $student->id)
            ->update(array_filter([
                'specialty_id' => $student->specialty_id,
                'school_academic_year_id' => $student->school_academic_year_id,
                'updated_at' => now(),
            ]));
    }

    /**
     * Moves a student from the branch they are enrolled in ($fromBranchId,
     * the admin's) to another branch of the same school, in one transaction:
     * the current enrolment ends as transferred on $effectiveAt and a new
     * active one starts in the destination branch. The student keeps their
     * account; their records stay with the branch they were made in.
     *
     * @param array{school_branch_id:string, specialty_id:string, student_batch_id:string, school_academic_year_id?:?string, effective_at?:?string, matricule?:?string} $destination
     * @return array{from: StudentEnrollment, to: StudentEnrollment}
     */
    public function transfer(Student $student, string $fromBranchId, array $destination): array
    {
        $effectiveAt = isset($destination['effective_at']) ? Carbon::parse($destination['effective_at']) : now();
        if ($effectiveAt->isAfter(now()->endOfDay())) {
            throw $this->refusal('Transfer Date In The Future', 'A transfer takes effect today or on an earlier date.');
        }

        $result = DB::transaction(function () use ($student, $fromBranchId, $destination, $effectiveAt) {
            // Locks the student's current enrolment: two transfers of the same student cannot both pass.
            $current = StudentEnrollment::where('current_student_id', $student->id)->lockForUpdate()->first();
            if (!$current || $current->school_branch_id !== $fromBranchId) {
                throw new AppException('The student is not enrolled in this school branch.', 404, 'Student Not Enrolled Here', 'This student is not currently enrolled in your school branch, so you cannot transfer them.');
            }

            $to = Schoolbranches::find($destination['school_branch_id']);
            $from = Schoolbranches::find($fromBranchId);
            if (!$to || !$from || $to->school_id !== $from->school_id) {
                // Only branches of the same school: a transfer never reaches another institution.
                throw $this->refusal('Destination Branch Not Found', 'Choose another branch of your school to transfer the student to.', 404);
            }
            if ($to->id === $from->id) {
                throw $this->refusal('Same Branch', 'The student is already enrolled in this branch. Choose another branch.');
            }
            if ($effectiveAt->lt($current->enrolled_at ?? $effectiveAt)) {
                throw $this->refusal('Transfer Date Too Early', 'A transfer cannot take effect before the student enrolled in their current branch (' . $current->enrolled_at->toDateString() . ').');
            }

            $specialty = $this->specialtyIn($to->id, $destination['specialty_id']);
            $currentSpecialty = Specialty::find($current->specialty_id);
            if ($currentSpecialty && $specialty->level_id !== $currentSpecialty->level_id) {
                throw $this->refusal('Specialty Not Compatible', "The student is at {$currentSpecialty->level?->name} level; choose a specialty of that level in the destination branch.");
            }

            $year = !empty($destination['school_academic_year_id'])
                ? $this->academicYearFor($specialty, $destination['school_academic_year_id'], $effectiveAt)
                : $this->tuitionFees->applicableAcademicYearFor($to->id, $specialty->id);

            if (!Studentbatch::where('school_branch_id', $to->id)->whereKey($destination['student_batch_id'])->exists()) {
                throw $this->refusal('Batch Not Found', 'Choose a batch of the destination branch.', 404);
            }

            $matricule = array_key_exists('matricule', $destination)
                ? CreateStudentService::normalizeMatricule($destination['matricule'])
                : $student->matricule;
            if ($matricule !== null) {
                CreateStudentService::assertMatriculeFree($matricule, $to->id, $student->id);
            }

            $current->update(['enrollment_status' => StudentEnrollment::TRANSFERRED, 'ended_at' => $effectiveAt]);
            $new = $this->open($student, $to->id, $specialty->id, $year?->id, $effectiveAt);

            $student->forceFill(['student_batch_id' => $destination['student_batch_id'], 'matricule' => $matricule]);
            $this->mirror($student, $new);

            return ['from' => $current->fresh(), 'to' => $new];
        });

        // Bills the destination year's tuition as registration does; earlier bills stay with the old branch.
        $this->tuitionFees->syncStudent($student->enterEnrollment($result['to']));

        return $result;
    }

    /**
     * The student's enrolments, oldest first, with their branch, specialty
     * (and level) and academic year: the history a profile shows.
     *
     * @return Collection<int, StudentEnrollment>
     */
    public function history(Student $student): Collection
    {
        return $student->enrollments()
            ->with(['schoolBranch:id,name,abbreviation', 'specialty:id,specialty_name,level_id', 'specialty.level:id,name,level', 'schoolAcademicYear:id,start_date,end_date,system_academic_year_id', 'schoolAcademicYear.systemAcademicYear'])
            ->get();
    }

    /**
     * The enrolment history a viewer may see. A student sees all of their
     * own. A school admin sees a student who is or was enrolled in their
     * branch, and only the enrolments in branches of their own school. Anyone
     * else sees nothing.
     *
     * @return Collection<int, StudentEnrollment>
     */
    public function historyFor(object $currentSchool, string $studentId, ?object $viewer): Collection
    {
        if ($viewer instanceof Student) {
            if ($viewer->id !== $studentId) {
                throw new AppException('Students can only see their own enrolments.', 403, 'Not Allowed', 'You can only see your own enrolment history.');
            }

            return $this->history($viewer);
        }
        if (!$viewer instanceof \App\Models\Schooladmin) {
            throw new AppException('Only school administrators can see enrolment histories.', 403, 'Not Allowed', 'You are not allowed to see this student\'s enrolment history.');
        }

        $student = Student::enrolledIn($currentSchool->id, StudentEnrollment::STATUSES)->find($studentId);
        if (!$student) {
            throw new AppException('Student not found.', 404, 'Student Not Found', 'This student is not and was never enrolled in your school branch.');
        }
        $schoolBranches = Schoolbranches::where('school_id', $currentSchool->school_id)->pluck('id')->flip();

        return $this->history($student)->filter(fn(StudentEnrollment $enrollment) => $schoolBranches->has($enrollment->school_branch_id))->values();
    }

    /**
     * Where a student enrolled in $currentSchool can be transferred: the other
     * branches of the school, each with its specialties at the student's
     * level, its batches and the academic years of those specialties that
     * have not ended.
     */
    public function transferOptions(object $currentSchool, string $studentId): array
    {
        $student = Student::inBranch($currentSchool->id)->with('specialty.level')->find($studentId);
        if (!$student) {
            throw new AppException('Student not found.', 404, 'Student Not Found', 'This student is not currently enrolled in your school branch.');
        }

        $branches = Schoolbranches::where('school_id', $currentSchool->school_id)
            ->where('id', '!=', $currentSchool->id)
            ->orderBy('name')
            ->get(['id', 'name', 'abbreviation']);
        $branchIds = $branches->pluck('id');
        $levelId = $student->specialty?->level_id;

        $specialties = Specialty::whereIn('school_branch_id', $branchIds)
            ->when($levelId, fn($query) => $query->where('level_id', $levelId))
            ->orderBy('specialty_name')
            ->get(['id', 'specialty_name', 'school_branch_id', 'level_id'])
            ->groupBy('school_branch_id');
        $years = SchoolAcademicYear::whereIn('specialty_id', $specialties->flatten()->pluck('id'))
            ->whereDate('end_date', '>=', now()->toDateString())
            ->with('systemAcademicYear:id,name')
            ->orderByDesc('start_date')
            ->get(['id', 'specialty_id', 'start_date', 'end_date', 'system_academic_year_id'])
            ->groupBy('specialty_id');
        $batches = Studentbatch::whereIn('school_branch_id', $branchIds)->orderBy('name')->get(['id', 'name', 'school_branch_id'])->groupBy('school_branch_id');

        return [
            'student' => [
                'id' => $student->id,
                'name' => $student->name,
                'matricule' => $student->matricule,
                'specialty' => $student->specialty?->specialty_name,
                'level_name' => $student->specialty?->level?->name,
            ],
            'branches' => $branches->map(fn($branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'abbreviation' => $branch->abbreviation,
                'specialties' => $specialties->get($branch->id, collect())->map(fn($specialty) => [
                    'id' => $specialty->id,
                    'name' => $specialty->specialty_name,
                    'academic_years' => $years->get($specialty->id, collect())->map(fn($year) => [
                        'id' => $year->id,
                        'name' => $year->systemAcademicYear?->name,
                        'start_date' => substr((string) $year->start_date, 0, 10),
                        'end_date' => substr((string) $year->end_date, 0, 10),
                    ])->values(),
                ])->values(),
                'batches' => $batches->get($branch->id, collect())->map(fn($batch) => ['id' => $batch->id, 'name' => $batch->name])->values(),
            ])->values(),
        ];
    }

    private function open(Student $student, string $branchId, string $specialtyId, ?string $academicYearId, CarbonInterface $at, string $status = StudentEnrollment::ACTIVE): StudentEnrollment
    {
        try {
            // A savepoint, so a concurrent enrolment that wins the race leaves the outer transaction usable.
            return DB::transaction(fn() => StudentEnrollment::create([
                'student_id' => $student->id,
                'school_branch_id' => $branchId,
                'specialty_id' => $specialtyId,
                'school_academic_year_id' => $academicYearId,
                'enrollment_status' => $status,
                'enrolled_at' => $at,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new AppException('The student is already enrolled.', 409, 'Already Enrolled', 'This student already has a current enrolment.');
        }
    }

    /** Keeps the current enrolment's placement on `students`, and puts the loaded student in it. */
    private function mirror(Student $student, StudentEnrollment $enrollment): void
    {
        $student->forceFill([
            'specialty_id' => $enrollment->specialty_id,
            'school_academic_year_id' => $enrollment->school_academic_year_id,
        ])->saveQuietly();

        $student->setRelation('currentEnrollment', $enrollment->isCurrent() ? $enrollment : null);
        $student->enterEnrollment($enrollment);
    }

    private function specialtyIn(string $branchId, string $specialtyId): Specialty
    {
        $specialty = Specialty::where('school_branch_id', $branchId)->with('level')->find($specialtyId);
        if (!$specialty) {
            throw $this->refusal('Specialty Not Found', 'The specialty does not exist in this school branch.', 404);
        }

        return $specialty;
    }

    /** The specialty's academic year, refused when it belongs elsewhere or ended before $at. */
    private function academicYearFor(Specialty $specialty, string $academicYearId, CarbonInterface $at): SchoolAcademicYear
    {
        $year = SchoolAcademicYear::where('school_branch_id', $specialty->school_branch_id)
            ->where('specialty_id', $specialty->id)
            ->find($academicYearId);
        if (!$year) {
            throw $this->refusal('Academic Year Not Compatible', "Choose an academic year of {$specialty->specialty_name}.", 422);
        }
        if (substr((string) $year->end_date, 0, 10) < $at->toDateString()) {
            throw $this->refusal('Academic Year Ended', 'This academic year ended before the enrolment date. Choose a current academic year.', 422);
        }

        return $year;
    }

    private function refusal(string $title, string $description, int $code = 422): AppException
    {
        return new AppException($description, $code, $title, $description);
    }
}
