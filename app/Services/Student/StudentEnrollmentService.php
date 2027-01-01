<?php

namespace App\Services\Student;

use App\Exceptions\AppException;
use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\Parents;
use App\Models\Schoolbranches;
use App\Models\Specialty;
use App\Models\Student;
use App\Models\Student\StudentEnrollment;
use App\Models\Student\StudentTransferRequest;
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
     * Moves a student from the branch they are enrolled in ($fromBranchId)
     * to another branch, of the same school or another one, in one
     * transaction: the current enrolment ends as transferred on $effectiveAt
     * and a new active one starts in the destination branch, with the
     * guardian brought into that branch. The student keeps their account;
     * their records stay with the branch they were made in. Only called when
     * the destination approves a transfer request.
     *
     * @param array{school_branch_id:string, specialty_id:string, student_batch_id:string, school_academic_year_id?:?string, effective_at?:?string, matricule?:?string} $destination
     * @return array{from: StudentEnrollment, to: StudentEnrollment}
     */
    public function transfer(Student $student, string $fromBranchId, array $destination, ?callable $within = null): array
    {
        $effectiveAt = isset($destination['effective_at']) ? Carbon::parse($destination['effective_at']) : now();
        if ($effectiveAt->isAfter(now()->endOfDay())) {
            throw $this->refusal('Transfer Date In The Future', 'A transfer takes effect today or on an earlier date.');
        }

        $result = DB::transaction(function () use ($student, $fromBranchId, $destination, $effectiveAt, $within) {
            // Locks the student's current enrolment: two transfers of the same student cannot both pass.
            $current = StudentEnrollment::where('current_student_id', $student->id)->lockForUpdate()->first();
            if (!$current || $current->school_branch_id !== $fromBranchId) {
                throw new AppException('The student is not enrolled in this school branch.', 404, 'Student Not Enrolled Here', 'This student is not currently enrolled in your school branch, so you cannot transfer them.');
            }

            // Any branch, of this school or another: a transfer is only made once the receiving
            // branch approves the request (StudentTransferRequestService::approve()).
            $to = Schoolbranches::find($destination['school_branch_id']);
            $from = Schoolbranches::find($fromBranchId);
            if (!$to || !$from) {
                throw $this->refusal('Destination Branch Not Found', 'The branch the student is transferring to no longer exists.', 404);
            }
            if ($to->id === $from->id) {
                throw $this->refusal('Same Branch', 'The student is already enrolled in this branch. Choose another branch.');
            }
            if ($effectiveAt->lt($current->enrolled_at ?? $effectiveAt)) {
                throw $this->refusal('Transfer Date Too Early', 'A transfer cannot take effect before the student enrolled in their current branch (' . $current->enrolled_at->toDateString() . ').');
            }

            // Any specialty of the receiving branch, at any level: that school places the student.
            $specialty = $this->specialtyIn($to->id, $destination['specialty_id']);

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

            $student->forceFill([
                'student_batch_id' => $destination['student_batch_id'],
                'matricule' => $matricule,
                'guardian_id' => $this->guardianIn($student, $to->id),
            ]);
            $this->mirror($student, $new);
            $result = ['from' => $current->fresh(), 'to' => $new];
            // Work that must succeed or fail with the transfer (recording the approved request).
            if ($within) {
                $within($result);
            }

            return $result;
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
     * own. A school admin sees the whole history of a student who is or was
     * enrolled in their branch, or whom another branch asked them to take in
     * (a pending transfer request). Anyone else sees nothing.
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

        $student = Student::where(fn($query) => $query
            ->enrolledIn($currentSchool->id, StudentEnrollment::STATUSES)
            ->orWhereHas('transferRequests', fn($requests) => $requests
                ->where('to_school_branch_id', $currentSchool->id)
                ->where('status', StudentTransferRequest::PENDING)))
            ->find($studentId);
        if (!$student) {
            throw new AppException('Student not found.', 404, 'Student Not Found', 'This student is not and was never enrolled in your school branch.');
        }

        return $this->history($student);
    }

    /**
     * The student's guardian as a guardian of $branchId: guardians belong to
     * a branch, so one of another branch is copied into it, or matched to a
     * guardian there with the same phone number. The original stays with
     * the branch the student left.
     */
    private function guardianIn(Student $student, string $branchId): ?string
    {
        $guardian = $student->guardian_id ? Parents::find($student->guardian_id) : null;
        if (!$guardian || $guardian->school_branch_id === $branchId) {
            return $student->guardian_id;
        }

        $phone = trim((string) $guardian->phone);
        $existing = $phone !== '' ? Parents::where('school_branch_id', $branchId)->where('phone', $phone)->first() : null;

        return ($existing ?? Parents::create([
            'name' => $guardian->name,
            'address' => $guardian->address,
            'phone' => $guardian->phone,
            'preferred_language' => $guardian->preferred_language,
            'preferred_contact_method' => $guardian->preferred_contact_method,
            'school_branch_id' => $branchId,
        ]))->id;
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
