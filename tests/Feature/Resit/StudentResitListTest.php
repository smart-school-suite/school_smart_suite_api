<?php

namespace Tests\Feature\Resit;

use App\Models\Schooladmin;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The student app's Resits tab: GET student-resit/student/{studentId}/resits
 * (and the per-semester, carry-over and details endpoints beside it).
 */
class StudentResitListTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase;

    private const URL = '/api/v1/student-resit/student/stu-1/resits';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('system_academic_years')->insert(['id' => 'sys', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('levels')->insert(['id' => 'lvl-2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'l2', 'level_type_id' => 't']);
        DB::table('specialties')->insert(['id' => 'swe', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-2']);
        DB::table('school_academic_years')->insert(['id' => 'sy', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => 'swe', 'system_academic_year_id' => 'sys', 'school_branch_id' => 'branch-1']);
        DB::table('semesters')->insert([
            ['id' => 'second', 'name' => 'Second Semester', 'count' => 2, 'program_name' => 's2'],
            ['id' => 'first', 'name' => 'First Semester', 'count' => 1, 'program_name' => 's1'],
        ]);
        DB::table('exam_types')->insert([
            ['id' => 'et-1', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'e1', 'semester_id' => 'first'],
            ['id' => 'et-2', 'exam_name' => 'Second Semester Exam', 'semester' => 'second', 'type' => 'exam', 'program_name' => 'e2', 'semester_id' => 'second'],
        ]);
        DB::table('exams')->insert([
            ['id' => 'exam-1', 'exam_type_id' => 'et-1', 'school_year_id' => 'sy', 'start_date' => '2027-01-10', 'end_date' => '2027-01-20', 'max_score' => 70, 'school_branch_id' => 'branch-1'],
            ['id' => 'exam-2', 'exam_type_id' => 'et-2', 'school_year_id' => 'sy', 'start_date' => '2027-06-10', 'end_date' => '2027-06-20', 'max_score' => 70, 'school_branch_id' => 'branch-1'],
        ]);
        foreach (['stu-1', 'stu-2'] as $id) {
            DB::table('students')->insert(['id' => $id, 'name' => $id, 'first_name' => $id, 'last_name' => 'L', 'email' => "$id@example.com", 'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        }
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'N', 'name' => 'Fon N', 'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fon', 'school_branch_id' => 'branch-1']);
        DB::table('courses')->insert([
            ['id' => 'c-mat', 'course_code' => 'MAT101', 'course_title' => 'Calculus I', 'credit' => 3, 'school_branch_id' => 'branch-1', 'semester_id' => 'first'],
            ['id' => 'c-swe', 'course_code' => 'SWE101', 'course_title' => 'Programming', 'credit' => 4, 'school_branch_id' => 'branch-1', 'semester_id' => 'first'],
            ['id' => 'c-lin', 'course_code' => 'MAT102', 'course_title' => 'Linear Algebra', 'credit' => 3, 'school_branch_id' => 'branch-1', 'semester_id' => 'second'],
        ]);

        // Created out of semester order, to show the groups are sorted.
        $this->resit('r-lin', 'stu-1', 'c-lin', 'exam-2', 3000, false, '2027-07-01 09:00:00');
        $this->resit('r-mat', 'stu-1', 'c-mat', 'exam-1', 3000, false, '2027-02-01 09:00:00');
        $this->resit('r-swe', 'stu-1', 'c-swe', 'exam-1', 5000, true, '2027-02-02 09:00:00');
        $this->resit('r-other', 'stu-2', 'c-mat', 'exam-1', 3000, false, '2027-02-01 09:00:00');
        DB::table('resit_fee_transactions')->insert(['id' => 't1', 'transaction_id' => 'TX1', 'amount' => 2000, 'payment_method' => 'cash', 'resitfee_id' => 'r-swe', 'school_branch_id' => 'branch-1', 'created_at' => '2027-02-10 09:00:00']);

        $this->activateStudents();
    }

    private function resit(string $id, string $student, string $course, string $exam, float $fee, bool $carryOver, string $at): void
    {
        DB::table('student_resits')->insert(['id' => $id, 'payment_status' => 'unpaid', 'fee' => $fee, 'attempts' => $carryOver ? 2 : 1, 'iscarry_over' => $carryOver ? 1 : 0, 'school_branch_id' => 'branch-1', 'course_id' => $course, 'exam_id' => $exam, 'student_id' => $student, 'created_at' => $at]);
    }

    private function asStudent(string $id = 'stu-1')
    {
        $student = Student::find($id);
        Sanctum::actingAs($student);
        return $this->actingAs($student, 'student');
    }

    public function test_a_student_gets_their_resits_grouped_with_full_details(): void
    {
        $groups = $this->asStudent()->getJson(self::URL)->assertOk()->json('data');

        $this->assertSame(['Carry Over', 'First Semester Resit', 'Second Semester Resit'], array_column($groups, 'type'));
        $this->assertSame(['carry-over', 'first', 'second'], array_column($groups, 'typeId'));
        $this->assertSame([['r-swe'], ['r-mat'], ['r-lin']], array_map(fn ($g) => array_column($g['resits'], 'id'), $groups));

        $carry = $groups[0]['resits'][0];
        $this->assertSame(['SWE101', 'Programming', 'First Semester Exam', 'First Semester'], [$carry['course_code'], $carry['course_title'], $carry['exam_name'], $carry['semester']]);
        $this->assertSame(['Software Engineering', 'Level 200', '2026/2027'], [$carry['specialty_name'], $carry['level_name'], $carry['academic_year']]);
        // attempts counts the resit scores recorded (none here), not the stored column.
        $this->assertEquals([5000, 5000, 2000, 3000, 1, 0], [$carry['resit_fee'], $carry['amount'], $carry['amount_paid'], $carry['balance'], $carry['transactions'], $carry['attempts']]);
        $this->assertTrue($carry['is_carry_over']);
        $this->assertNull($carry['resit_score']);
    }

    public function test_a_student_with_no_resits_gets_an_empty_list(): void
    {
        DB::table('student_resits')->where('student_id', 'stu-1')->delete();
        $this->assertSame([], $this->asStudent()->getJson(self::URL)->assertOk()->json('data'));
    }

    public function test_a_student_cannot_list_another_students_resits(): void
    {
        $this->asStudent('stu-2')->getJson(self::URL)->assertForbidden();
        $this->asStudent('stu-2')->getJson('/api/v1/student-resit/student/stu-1/carry-overs')->assertForbidden();
        $this->asStudent('stu-2')->getJson('/api/v1/student-resit/student/stu-1/semester/first/resits')->assertForbidden();
    }

    public function test_a_student_cannot_open_another_students_resit(): void
    {
        $this->asStudent('stu-2')->getJson('/api/v1/student-resit/resits/r-swe')->assertNotFound();
        $this->asStudent()->getJson('/api/v1/student-resit/resits/r-swe')->assertOk()->assertJsonPath('data.course_code', 'SWE101');
    }

    public function test_a_school_admin_can_list_a_students_resits(): void
    {
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');

        $this->assertCount(3, $this->getJson(self::URL)->assertOk()->json('data'));
    }

    public function test_resits_from_one_semester(): void
    {
        $group = $this->asStudent()->getJson('/api/v1/student-resit/student/stu-1/semester/first/resits')->assertOk()->json('data');

        $this->assertSame('First Semester Resit', $group['type']);
        $this->assertSame(['r-mat', 'r-swe'], array_column($group['resits'], 'id'));
    }

    public function test_carry_overs_grouped_by_semester(): void
    {
        $groups = $this->asStudent()->getJson('/api/v1/student-resit/student/stu-1/carry-overs')->assertOk()->json('data');

        $this->assertSame(['First Semester Carry Over'], array_column($groups, 'type'));
        $this->assertSame(['r-swe'], array_column($groups[0]['resits'], 'id'));
    }
}
