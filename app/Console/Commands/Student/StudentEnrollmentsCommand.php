<?php

namespace App\Console\Commands\Student;

use App\Support\Student\StudentEnrollmentBackfill;
use Illuminate\Console\Command;

/**
 * Creates the enrolments existing students are missing (while
 * students.school_branch_id still exists) and reports the state of every
 * student's enrolment. Safe to run at any time, as often as needed.
 */
class StudentEnrollmentsCommand extends Command
{
    protected $signature = 'students:enrollments {--check : Only report; create nothing}';

    protected $description = 'Give existing students their enrolment, and report students whose enrolment needs attention';

    public function handle(StudentEnrollmentBackfill $backfill): int
    {
        if (!$this->option('check') && StudentEnrollmentBackfill::canCopy()) {
            $copied = $backfill->run();
            $this->info("Students: {$copied['students']}; enrolments created: {$copied['created']}; already enrolled: {$copied['already_enrolled']}.");
            $this->line("Academic year from the student: {$copied['year_from_student']}; from their fees: {$copied['year_from_fees']}.");
            $this->problems([
                'No academic year could be determined (left empty)' => 'year_missing',
                'Several academic years were possible (left empty)' => 'year_ambiguous',
                "The student's academic year belongs to another branch (not used)" => 'year_in_other_branch',
                "The student's specialty belongs to another branch (copied as it was)" => 'specialty_in_other_branch',
                'No registration date: enrolled from today' => 'no_created_at',
            ], $copied);
        }

        $check = $backfill->verify();
        $this->info("Students: {$check['students']}; enrolments: {$check['enrollments']}; with no current enrolment: {$check['without_current_enrollment_count']}.");
        $this->problems([
            'Students with no enrolment at all' => 'without_enrollment',
            'Students not enrolled in the branch students.school_branch_id names' => 'branch_mismatch',
            'Current enrolments with no academic year' => 'year_unknown',
        ], $check);

        if (!$check['ok']) {
            $this->error('Some students are not correctly enrolled yet.');

            return self::FAILURE;
        }
        $this->info('Every student has an enrolment.');

        return self::SUCCESS;
    }

    private function problems(array $labels, array $report): void
    {
        foreach ($labels as $label => $key) {
            $count = $report["{$key}_count"];
            if ($count > 0) {
                $this->warn("{$label}: {$count}. First ids: " . implode(', ', $report[$key]));
            }
        }
    }
}
