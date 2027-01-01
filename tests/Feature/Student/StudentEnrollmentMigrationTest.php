<?php

namespace Tests\Feature\Student;

use App\Models\Student\StudentEnrollment;
use App\Support\Student\StudentEnrollmentBackfill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Existing students get the enrolment their row describes, and
 * students.school_branch_id is dropped only once every one of them has it.
 *
 * Each test puts the database back as it was before enrolments (the real
 * migration's rollback), adds students the old way, then runs the real
 * backfill and migration.
 */
class StudentEnrollmentMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const DROP = 'database/migrations/02_people/2027_01_02_100000_drop_school_branch_id_from_students.php';

    protected function setUp(): void
    {
        parent::setUp();

        (require base_path(self::DROP))->down();
        $this->assertTrue(Schema::hasColumn('students', 'school_branch_id'));

        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'North', 'abbreviation' => 'NT'],
        ]);
        $specialty = ['registration_fee' => 0, 'school_fee' => 100, 'department_id' => 'd', 'level_id' => 'l', 'status' => 'active'];
        DB::table('specialties')->insert([
            $specialty + ['id' => 'spec-1', 'specialty_name' => 'SWE', 'school_branch_id' => 'branch-1'],
            $specialty + ['id' => 'spec-2', 'specialty_name' => 'NET', 'school_branch_id' => 'branch-2'],
        ]);
        $year = ['system_academic_year_id' => 'sys', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31'];
        DB::table('school_academic_years')->insert([
            $year + ['id' => 'year-1', 'specialty_id' => 'spec-1', 'school_branch_id' => 'branch-1'],
            $year + ['id' => 'year-1-old', 'specialty_id' => 'spec-1', 'school_branch_id' => 'branch-1', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31'],
            $year + ['id' => 'year-2', 'specialty_id' => 'spec-2', 'school_branch_id' => 'branch-2'],
        ]);
    }

    /** A student as they were stored before enrolments. */
    private function legacyStudent(string $id, array $row = []): void
    {
        DB::table('students')->insert($row + [
            'id' => $id, 'name' => $id, 'first_name' => $id, 'last_name' => $id, 'email' => "$id@x.com", 'password' => 'x', 'username' => $id,
            'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1', 'school_academic_year_id' => null,
            'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r',
            'created_at' => '2026-09-10 09:00:00', 'updated_at' => '2026-09-10 09:00:00',
        ]);
    }

    private function fee(string $table, string $studentId, string $yearId, string $specialty = 'spec-1', string $branch = 'branch-1'): void
    {
        DB::table($table)->insert([
            'id' => "$table-$studentId-$yearId", 'student_id' => $studentId, 'school_branch_id' => $branch, 'specialty_id' => $specialty,
            'school_academic_year_id' => $yearId, ($table === 'tuition_fees' ? 'tution_fee_total' : 'amount') => 100,
        ]);
    }

    private function seedLegacyStudents(): void
    {
        // The year is on the student.
        $this->legacyStudent('with-year', ['school_academic_year_id' => 'year-1']);
        // No year on the student, but one billed year.
        $this->legacyStudent('billed-once');
        $this->fee('tuition_fees', 'billed-once', 'year-1');
        $this->fee('registration_fees', 'billed-once', 'year-1');
        // Billed for two years: which one is theirs is not known.
        $this->legacyStudent('billed-twice');
        $this->fee('tuition_fees', 'billed-twice', 'year-1');
        $this->fee('tuition_fees', 'billed-twice', 'year-1-old');
        // Nothing to go on.
        $this->legacyStudent('no-year');
        // A year of another branch on the student: not used, and their fees have none.
        $this->legacyStudent('foreign-year', ['school_academic_year_id' => 'year-2']);
        // Enrolled in branch 2.
        $this->legacyStudent('north', ['school_branch_id' => 'branch-2', 'specialty_id' => 'spec-2', 'school_academic_year_id' => 'year-2']);
    }

    public function test_every_existing_student_gets_the_enrolment_their_row_describes(): void
    {
        $this->seedLegacyStudents();
        $ids = DB::table('students')->orderBy('id')->pluck('id')->all();

        $report = (new StudentEnrollmentBackfill())->run();

        $this->assertSame(6, $report['students']);
        $this->assertSame(6, $report['created']);
        $this->assertSame($ids, DB::table('students')->orderBy('id')->pluck('id')->all(), 'Student ids are unchanged');

        $enrollments = StudentEnrollment::all()->keyBy('student_id');
        $this->assertCount(6, $enrollments);
        foreach (DB::table('students')->get() as $student) {
            $enrollment = $enrollments[$student->id];
            $this->assertSame([$student->school_branch_id, $student->specialty_id, StudentEnrollment::ACTIVE, '2026-09-10 09:00:00'], [
                $enrollment->school_branch_id, $enrollment->specialty_id, $enrollment->enrollment_status, $enrollment->enrolled_at->toDateTimeString(),
            ], $student->id);
            $this->assertNull($enrollment->ended_at);
        }

        $this->assertSame('year-1', $enrollments['with-year']->school_academic_year_id);
        $this->assertSame('year-1', $enrollments['billed-once']->school_academic_year_id);
        $this->assertSame('year-2', $enrollments['north']->school_academic_year_id);
        // Never guessed: left empty and reported.
        $this->assertNull($enrollments['billed-twice']->school_academic_year_id);
        $this->assertNull($enrollments['no-year']->school_academic_year_id);
        $this->assertNull($enrollments['foreign-year']->school_academic_year_id);

        $this->assertSame([2, 1], [$report['year_from_student'], $report['year_from_fees']]);
        $this->assertSame(['billed-twice'], $report['year_ambiguous']);
        $this->assertEqualsCanonicalizing(['no-year', 'foreign-year'], $report['year_missing']);
        $this->assertSame(['foreign-year'], $report['year_in_other_branch']);
        $this->assertSame(0, $report['specialty_in_other_branch_count']);
    }

    public function test_running_it_again_creates_nothing_and_changes_nothing(): void
    {
        $this->seedLegacyStudents();
        $backfill = new StudentEnrollmentBackfill();
        $backfill->run();
        $before = StudentEnrollment::orderBy('id')->get()->toArray();

        $again = $backfill->run();

        $this->assertSame([0, 6], [$again['created'], $again['already_enrolled']]);
        $this->assertSame($before, StudentEnrollment::orderBy('id')->get()->toArray());
    }

    public function test_an_enrolment_that_already_exists_is_kept_as_it_is(): void
    {
        $this->legacyStudent('ada');
        DB::table('student_enrollments')->insert([
            'id' => 'kept', 'student_id' => 'ada', 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1', 'school_academic_year_id' => 'year-1-old',
            'enrollment_status' => StudentEnrollment::ACTIVE, 'enrolled_at' => '2025-09-01',
        ]);

        $this->assertSame(0, (new StudentEnrollmentBackfill())->run()['created']);
        $this->assertSame(['kept'], StudentEnrollment::pluck('id')->all());
        $this->assertSame('year-1-old', StudentEnrollment::find('kept')->school_academic_year_id);
    }

    public function test_a_specialty_of_another_branch_is_copied_as_it_was_and_reported(): void
    {
        $this->legacyStudent('mixed', ['specialty_id' => 'spec-2']);

        $report = (new StudentEnrollmentBackfill())->run();

        $this->assertSame(['mixed'], $report['specialty_in_other_branch']);
        $this->assertSame(['branch-1', 'spec-2'], [StudentEnrollment::first()->school_branch_id, StudentEnrollment::first()->specialty_id]);
    }

    public function test_the_migration_drops_the_column_once_everyone_is_enrolled(): void
    {
        $this->seedLegacyStudents();

        (require base_path(self::DROP))->up();

        $this->assertFalse(Schema::hasColumn('students', 'school_branch_id'));
        $this->assertSame(6, StudentEnrollment::count());
        $check = (new StudentEnrollmentBackfill())->verify();
        $this->assertTrue($check['ok']);
        $this->assertSame(3, $check['year_unknown_count']);
        $this->assertSame(0, $check['without_enrollment_count']);

        $this->artisan('students:enrollments --check')->assertSuccessful();
    }

    public function test_the_migration_keeps_the_column_when_a_student_is_enrolled_elsewhere(): void
    {
        $this->legacyStudent('ada');
        DB::table('student_enrollments')->insert([
            'id' => 'elsewhere', 'student_id' => 'ada', 'school_branch_id' => 'branch-2', 'specialty_id' => 'spec-2',
            'enrollment_status' => StudentEnrollment::ACTIVE, 'enrolled_at' => '2026-09-01',
        ]);

        try {
            (require base_path(self::DROP))->up();
            $this->fail('The column was dropped');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 are not enrolled in their branch', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('students', 'school_branch_id'));
        $this->assertSame('branch-1', DB::table('students')->where('id', 'ada')->value('school_branch_id'));
        $this->artisan('students:enrollments --check')->assertFailed();
    }

    public function test_rolling_back_puts_each_student_back_in_their_current_branch(): void
    {
        $this->seedLegacyStudents();
        $drop = require base_path(self::DROP);
        $drop->up();
        // A transfer happened after the migration.
        DB::table('student_enrollments')->where('student_id', 'with-year')->update(['enrollment_status' => StudentEnrollment::TRANSFERRED, 'ended_at' => now()]);
        DB::table('student_enrollments')->insert([
            'id' => 'after', 'student_id' => 'with-year', 'school_branch_id' => 'branch-2', 'specialty_id' => 'spec-2',
            'enrollment_status' => StudentEnrollment::ACTIVE, 'enrolled_at' => now(),
        ]);

        $drop->down();

        $this->assertSame('branch-2', DB::table('students')->where('id', 'with-year')->value('school_branch_id'));
        $this->assertSame('branch-2', DB::table('students')->where('id', 'north')->value('school_branch_id'));
        $this->assertSame('branch-1', DB::table('students')->where('id', 'no-year')->value('school_branch_id'));
        $this->assertSame(7, StudentEnrollment::count(), 'The enrolments are kept');

        // Dropping the table would lose the transfer: refused.
        try {
            (require base_path('database/migrations/02_people/2027_01_02_090000_create_student_enrollments_table.php'))->down();
            $this->fail('The enrolment history was dropped');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 past enrolment(s)', $e->getMessage());
        }
        $this->assertSame(7, StudentEnrollment::count());
    }
}
