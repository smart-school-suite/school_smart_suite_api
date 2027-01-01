<?php

namespace App\Support\Student;

use App\Models\Student\StudentEnrollment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Gives every existing student the enrolment their `students` row describes,
 * and reports what could not be determined from reliable data.
 *
 * Per student, from their own row: the branch (students.school_branch_id),
 * the specialty (students.specialty_id) and the start date (created_at). The
 * academic year is students.school_academic_year_id when it belongs to that
 * branch; otherwise the single year their tuition and registration fees in
 * that branch and specialty were billed for. With no such year, or several,
 * the year is left empty and the student is reported: it is never guessed.
 *
 * Safe to run any number of times: a student who already has an enrolment is
 * skipped, and the database allows one current enrolment per student, so
 * nothing is ever duplicated or overwritten. Each chunk is one transaction.
 */
class StudentEnrollmentBackfill
{
    private const CHUNK = 500;

    /** Ids shown per problem in the report; the counts are always complete. */
    private const SAMPLE = 25;

    /** True while `students` still has the column the enrolments are copied from. */
    public static function canCopy(): bool
    {
        return Schema::hasTable('student_enrollments') && Schema::hasColumn('students', 'school_branch_id');
    }

    /**
     * Creates the missing enrolments and returns what it did.
     *
     * @return array{students:int, created:int, already_enrolled:int, year_from_student:int, year_from_fees:int, year_missing:array, year_ambiguous:array, year_in_other_branch:array, specialty_in_other_branch:array, no_created_at:array}
     */
    public function run(): array
    {
        $report = [
            'students' => 0,
            'created' => 0,
            'already_enrolled' => 0,
            'year_from_student' => 0,
            'year_from_fees' => 0,
            // Student ids, see SAMPLE; the *_count keys hold the totals.
            'year_missing' => [],
            'year_ambiguous' => [],
            'year_in_other_branch' => [],
            'specialty_in_other_branch' => [],
            'no_created_at' => [],
        ];
        $counts = array_fill_keys(['year_missing', 'year_ambiguous', 'year_in_other_branch', 'specialty_in_other_branch', 'no_created_at'], 0);
        $note = function (string $problem, string $studentId) use (&$report, &$counts) {
            $counts[$problem]++;
            if (count($report[$problem]) < self::SAMPLE) {
                $report[$problem][] = $studentId;
            }
        };

        DB::table('students')
            ->select(['id', 'school_branch_id', 'specialty_id', 'school_academic_year_id', 'created_at'])
            ->orderBy('id')
            ->chunkById(self::CHUNK, function (Collection $students) use (&$report, $note) {
                $report['students'] += $students->count();

                $enrolled = DB::table('student_enrollments')->whereIn('student_id', $students->pluck('id'))->distinct()->pluck('student_id')->flip();
                $todo = $students->reject(fn($student) => $enrolled->has($student->id));
                $report['already_enrolled'] += $students->count() - $todo->count();
                if ($todo->isEmpty()) {
                    return;
                }

                $specialtyBranch = DB::table('specialties')->whereIn('id', $todo->pluck('specialty_id')->filter()->unique())->pluck('school_branch_id', 'id');
                $yearBranch = DB::table('school_academic_years')->whereIn('id', $todo->pluck('school_academic_year_id')->filter()->unique())->pluck('school_branch_id', 'id');
                $feeYears = $this->feeYears($todo);

                $rows = [];
                foreach ($todo as $student) {
                    if (($specialtyBranch[$student->specialty_id] ?? null) !== $student->school_branch_id) {
                        // Copied as it is, so the student keeps working exactly as before; reported for a person to check.
                        $note('specialty_in_other_branch', $student->id);
                    }

                    $yearId = null;
                    if ($student->school_academic_year_id && ($yearBranch[$student->school_academic_year_id] ?? null) === $student->school_branch_id) {
                        $yearId = $student->school_academic_year_id;
                        $report['year_from_student']++;
                    } else {
                        if ($student->school_academic_year_id) {
                            $note('year_in_other_branch', $student->id);
                        }
                        $candidates = $feeYears[$student->id] ?? collect();
                        if ($candidates->count() === 1) {
                            $yearId = $candidates->first();
                            $report['year_from_fees']++;
                        } else {
                            $note($candidates->isEmpty() ? 'year_missing' : 'year_ambiguous', $student->id);
                        }
                    }

                    if (!$student->created_at) {
                        $note('no_created_at', $student->id);
                    }
                    $now = now();
                    $rows[] = [
                        'id' => (string) Str::uuid(),
                        'student_id' => $student->id,
                        'school_branch_id' => $student->school_branch_id,
                        'school_academic_year_id' => $yearId,
                        'specialty_id' => $student->specialty_id,
                        'enrollment_status' => StudentEnrollment::ACTIVE,
                        'enrolled_at' => $student->created_at ?? $now,
                        'ended_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::transaction(function () use ($rows, &$report) {
                    $report['created'] += DB::table('student_enrollments')->insertOrIgnore($rows);
                });
            });

        foreach ($counts as $problem => $count) {
            $report["{$problem}_count"] = $count;
        }

        return $report;
    }

    /**
     * The academic years each student was billed for in their own branch and
     * specialty, from tuition and registration fees.
     *
     * @return Collection<string, Collection<int, string>>
     */
    private function feeYears(Collection $students): Collection
    {
        $years = collect();
        foreach (['tuition_fees', 'registration_fees'] as $table) {
            if (!Schema::hasColumn($table, 'school_academic_year_id')) {
                continue;
            }
            $years = $years->concat(
                DB::table($table)
                    ->join('students', 'students.id', '=', "{$table}.student_id")
                    ->whereIn("{$table}.student_id", $students->pluck('id'))
                    ->whereNotNull("{$table}.school_academic_year_id")
                    ->whereColumn("{$table}.school_branch_id", 'students.school_branch_id')
                    ->whereColumn("{$table}.specialty_id", 'students.specialty_id')
                    ->distinct()
                    ->get(["{$table}.student_id", "{$table}.school_academic_year_id"])
            );
        }

        return $years->groupBy('student_id')->map(fn(Collection $rows) => $rows->pluck('school_academic_year_id')->unique()->values());
    }

    /**
     * Checks the enrolments against the students, whether or not the old
     * column is still there. `ok` is false when a student has no enrolment,
     * or no longer matches the branch the old column gives.
     *
     * @return array{ok:bool, students:int, enrollments:int, without_enrollment:array, without_enrollment_count:int, without_current_enrollment_count:int, branch_mismatch:array, branch_mismatch_count:int, year_unknown_count:int, year_unknown:array}
     */
    public function verify(): array
    {
        $without = DB::table('students')
            ->whereNotExists(fn($q) => $q->from('student_enrollments')->whereColumn('student_enrollments.student_id', 'students.id'));

        $mismatch = collect();
        if (Schema::hasColumn('students', 'school_branch_id')) {
            // While the column exists, each student's current enrolment must be in that branch.
            $mismatch = DB::table('students')
                ->whereNotExists(fn($q) => $q->from('student_enrollments')
                    ->whereColumn('student_enrollments.student_id', 'students.id')
                    ->whereColumn('student_enrollments.school_branch_id', 'students.school_branch_id'));
        }

        $yearUnknown = DB::table('student_enrollments')->whereNull('school_academic_year_id')->whereIn('enrollment_status', StudentEnrollment::CURRENT);

        $report = [
            'students' => DB::table('students')->count(),
            'enrollments' => DB::table('student_enrollments')->count(),
            'without_enrollment_count' => (clone $without)->count(),
            'without_enrollment' => (clone $without)->orderBy('id')->limit(self::SAMPLE)->pluck('id')->all(),
            // Students whose enrolments have all ended (transferred, completed, withdrawn): not an error.
            'without_current_enrollment_count' => DB::table('students')
                ->whereNotExists(fn($q) => $q->from('student_enrollments')
                    ->whereColumn('student_enrollments.student_id', 'students.id')
                    ->whereIn('enrollment_status', StudentEnrollment::CURRENT))
                ->count(),
            'branch_mismatch_count' => $mismatch instanceof Collection ? 0 : (clone $mismatch)->count(),
            'branch_mismatch' => $mismatch instanceof Collection ? [] : (clone $mismatch)->orderBy('id')->limit(self::SAMPLE)->pluck('id')->all(),
            'year_unknown_count' => (clone $yearUnknown)->count(),
            'year_unknown' => (clone $yearUnknown)->orderBy('student_id')->limit(self::SAMPLE)->pluck('student_id')->all(),
        ];
        $report['ok'] = $report['without_enrollment_count'] === 0 && $report['branch_mismatch_count'] === 0;

        return $report;
    }
}
