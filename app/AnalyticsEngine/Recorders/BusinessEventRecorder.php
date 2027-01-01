<?php

namespace App\AnalyticsEngine\Recorders;

use App\AnalyticsEngine\AnalyticsManager;
use App\Events\AcademicYear\SchoolAcademicYearCreated;
use App\Events\Student\StudentRegistered;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Business events the application already announces as domain events. Modules
 * without one call Analytics::track() where the change happens; see
 * docs/analytics.md, "Adding an event".
 */
class BusinessEventRecorder
{
    public function __construct(private readonly AnalyticsManager $analytics) {}

    public function register(Dispatcher $events): void
    {
        // Raised inside the transaction that creates the student.
        $events->listen(StudentRegistered::class, function (StudentRegistered $event) {
            $this->analytics->critical('student.registered', [
                'student_id' => $event->student->id,
                'specialty_id' => $event->student->specialty_id,
            ], $this->branch($event->student->school_branch_id));
        });
        $events->listen(SchoolAcademicYearCreated::class, function (SchoolAcademicYearCreated $event) {
            $this->analytics->track('academic_year.created', [
                'academic_year_id' => $event->academicYear->id,
                'specialty_id' => $event->academicYear->specialty_id,
            ], $this->branch($event->academicYear->school_branch_id));
        });
    }

    /** The branch the record belongs to; the tenant follows from it. */
    private function branch(?string $branchId): array
    {
        return ['schoolBranchId' => $branchId, 'tenantId' => null];
    }
}
