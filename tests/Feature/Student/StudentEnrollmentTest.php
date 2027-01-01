<?php

namespace Tests\Feature\Student;

use App\Events\Student\StudentRegistered;
use App\Exceptions\AppException;
use App\Models\Role;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Student\StudentEnrollment;
use App\Services\Student\StudentEnrollmentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ActivatesStudents;
use Tests\TestCase;

/**
 * A student is one identity with enrolments: registration enrols them, an
 * approved transfer request ends one enrolment and starts another in the
 * receiving branch, and nothing recorded under the old enrolment moves.
 * (The request workflow itself: StudentTransferRequestTest.)
 *
 * School 1 has branches 1 (Main) and 2 (North); school 2 has branch X.
 */
class StudentEnrollmentTest extends TestCase
{
    use RefreshDatabase;
    use ActivatesStudents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-01 10:00:00');
        Notification::fake();

        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'North', 'abbreviation' => 'NT'],
            ['id' => 'branch-x', 'school_id' => 'school-2', 'name' => 'Other School', 'abbreviation' => 'OS'],
        ]);
        DB::table('levels')->insert([
            ['id' => 'level-1', 'name' => 'Level 100', 'level' => '100', 'program_name' => 'HND', 'level_type_id' => 'lt-1'],
            ['id' => 'level-2', 'name' => 'Level 200', 'level' => '200', 'program_name' => 'HND', 'level_type_id' => 'lt-1'],
        ]);
        $specialty = ['registration_fee' => 10000, 'school_fee' => 150000, 'department_id' => 'dept', 'status' => 'active'];
        DB::table('specialties')->insert([
            $specialty + ['id' => 'spec-1', 'specialty_name' => 'Software Engineering', 'level_id' => 'level-1', 'school_branch_id' => 'branch-1'],
            $specialty + ['id' => 'spec-1b', 'specialty_name' => 'Software Engineering', 'level_id' => 'level-2', 'school_branch_id' => 'branch-1'],
            $specialty + ['id' => 'spec-2', 'specialty_name' => 'Software Engineering', 'level_id' => 'level-1', 'school_branch_id' => 'branch-2'],
            $specialty + ['id' => 'spec-2b', 'specialty_name' => 'Networking', 'level_id' => 'level-2', 'school_branch_id' => 'branch-2'],
            $specialty + ['id' => 'spec-x', 'specialty_name' => 'Software Engineering', 'level_id' => 'level-1', 'school_branch_id' => 'branch-x'],
        ]);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        $year = ['system_academic_year_id' => 'sys-26', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31'];
        DB::table('school_academic_years')->insert([
            $year + ['id' => 'year-1', 'specialty_id' => 'spec-1', 'school_branch_id' => 'branch-1'],
            $year + ['id' => 'year-2', 'specialty_id' => 'spec-2', 'school_branch_id' => 'branch-2'],
            ['id' => 'year-2-old', 'specialty_id' => 'spec-2', 'school_branch_id' => 'branch-2', 'system_academic_year_id' => 'sys-26', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31'],
        ]);
        foreach (['1', '2', 'x'] as $branch) {
            DB::table('student_batches')->insert(['id' => "batch-$branch", 'name' => "Intake $branch", 'description' => 'x', 'status' => 'active', 'school_branch_id' => "branch-$branch"]);
            DB::table('school_admins')->insert([
                'id' => "admin-$branch", 'first_name' => 'A', 'last_name' => $branch, 'name' => "Admin $branch", 'email' => "admin-$branch@x.com",
                'password' => 'x', 'username' => "admin-$branch", 'school_branch_id' => "branch-$branch",
            ]);
        }
        DB::table('parents')->insert(['id' => 'guardian-1', 'name' => 'Paul Parent', 'address' => 'A', 'phone' => '670000000', 'school_branch_id' => 'branch-1']);
        DB::table('stu_par_relationships')->insert(['id' => 'rel-1', 'name' => 'Father', 'status' => 'active']);
        DB::table('genders')->insert(['id' => 'gender-1', 'name' => 'Female', 'status' => 'active']);
        Role::create(['name' => 'student', 'guard_name' => 'student']);

        // Ada: enrolled in branch 1, Software Engineering level 100, year 2026/2027, with a tuition fee there.
        static::insertStudents([
            'id' => 'ada', 'name' => 'Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@x.com',
            'password' => bcrypt('secret'), 'username' => 'ada', 'matricule' => 'MN001', 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1',
            'school_academic_year_id' => 'year-1', 'guardian_id' => 'guardian-1', 'student_batch_id' => 'batch-1', 'gender_id' => 'gender-1',
            'relationship_id' => 'rel-1', 'created_at' => '2026-09-05 08:00:00',
        ]);
        DB::table('student_enrollments')->where('student_id', 'ada')->update(['enrolled_at' => '2026-09-05 08:00:00']);
        DB::table('tuition_fees')->insert(['id' => 'fee-main', 'student_id' => 'ada', 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1', 'school_academic_year_id' => 'year-1', 'tution_fee_total' => 150000]);
    }

    private function actAs(string $branch): void
    {
        $admin = Schooladmin::find("admin-$branch");
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    /** Branch 1 asks to transfer Ada to $to; returns the request's id. */
    private function requestTransfer(string $to = 'branch-2'): string
    {
        $this->actAs('1');

        return $this->postJson('/api/v1/student-transfer', ['student_id' => 'ada', 'to_school_branch_id' => $to, 'reason' => 'The family is moving.'])
            ->assertCreated()
            ->json('data.id');
    }

    /** The receiving branch approves the request, placing Ada (default: North, Software Engineering level 100). */
    private function approve(string $requestId, array $placement = [], string $as = '2')
    {
        $this->actAs($as);

        return $this->postJson("/api/v1/student-transfer/{$requestId}/approve", $placement + [
            'specialty_id' => 'spec-2',
            'student_batch_id' => 'batch-2',
            'effective_at' => '2026-12-15',
        ]);
    }

    /** Branch 1 requests Ada's transfer to North, which approves it. */
    private function transfer(array $placement = [])
    {
        return $this->approve($this->requestTransfer(), $placement);
    }

    public function test_registering_a_student_creates_their_identity_and_first_enrolment(): void
    {
        Event::fake([StudentRegistered::class]);
        $this->actAs('1');

        $this->postJson('/api/v1/auth/student/register', [
            'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@x.com', 'specialty_id' => 'spec-1', 'guardian_id' => 'guardian-1',
            'student_batch_id' => 'batch-1', 'relationship_id' => 'rel-1', 'gender_id' => 'gender-1', 'DOB' => '2008-05-14',
        ])->assertCreated();

        $student = Student::where('email', 'jane@x.com')->firstOrFail();
        $this->assertSame(1, $student->enrollments()->count());
        $enrollment = $student->currentEnrollment;
        $this->assertSame(['branch-1', 'spec-1', StudentEnrollment::ACTIVE], [$enrollment->school_branch_id, $enrollment->specialty_id, $enrollment->enrollment_status]);
        $this->assertSame('branch-1', $student->school_branch_id);
        $this->assertTrue(Student::inBranch('branch-1')->whereKey($student->id)->exists());
        $this->assertFalse(Student::inBranch('branch-2')->whereKey($student->id)->exists());
    }

    public function test_registration_bills_the_year_and_records_it_on_the_enrolment(): void
    {
        $this->actAs('1');

        $this->postJson('/api/v1/auth/student/register', [
            'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@x.com', 'specialty_id' => 'spec-1', 'guardian_id' => 'guardian-1',
            'student_batch_id' => 'batch-1', 'relationship_id' => 'rel-1', 'gender_id' => 'gender-1', 'DOB' => '2008-05-14',
        ])->assertCreated();

        $student = Student::where('email', 'jane@x.com')->firstOrFail();
        $this->assertSame('year-1', $student->currentEnrollment->school_academic_year_id);
        $this->assertSame('year-1', $student->school_academic_year_id);
        $this->assertSame(1, $student->enrollments()->count(), 'Filling in the year is not a new enrolment');
    }

    public function test_the_add_student_options_show_the_year_a_new_student_joins(): void
    {
        $this->actAs('1');

        $specialties = collect($this->getJson('/api/v1/student/creation-options')->assertOk()->json('data.specialties'))->keyBy('id');

        $this->assertSame(['id' => 'year-1', 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31'], $specialties['spec-1']['academic_year']);
        $this->assertNull($specialties['spec-1b']['academic_year'], 'No academic year yet for level 200');
    }

    public function test_the_current_enrolment_is_the_active_one(): void
    {
        $student = Student::find('ada');

        $this->assertSame('enr-ada-branch-1', $student->currentEnrollment->id);
        $this->actAs('1');
        $this->getJson('/api/v1/student/ada')
            ->assertOk()
            ->assertJsonPath('data.current_enrollment.enrollment_status', 'active')
            ->assertJsonPath('data.current_enrollment.school_academic_year_id', 'year-1');
    }

    public function test_a_transfer_ends_the_old_enrolment_and_starts_an_active_one_in_the_new_branch(): void
    {
        $this->actAs('1');

        $this->transfer()
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.from_school_branch.name', 'Main')
            ->assertJsonPath('data.from_placement.specialty', 'Software Engineering')
            ->assertJsonPath('data.to_school_branch.name', 'North')
            ->assertJsonPath('data.to_placement.specialty', 'Software Engineering')
            ->assertJsonPath('data.to_placement.enrolled_at', '2026-12-15')
            // No year sent: the specialty's current one.
            ->assertJsonPath('data.to_placement.academic_year', '2026/2027');

        $old = StudentEnrollment::find('enr-ada-branch-1');
        $this->assertSame(StudentEnrollment::TRANSFERRED, $old->enrollment_status);
        $this->assertSame('2026-12-15', $old->ended_at->toDateString());
        $this->assertSame(['branch-1', 'spec-1', 'year-1'], [$old->school_branch_id, $old->specialty_id, $old->school_academic_year_id], 'The old enrolment keeps its context');

        $student = Student::find('ada');
        $this->assertSame('ada', $student->id, 'Same identity');
        $this->assertSame(2, $student->enrollments()->count());
        $this->assertSame(['branch-2', 'spec-2', 'year-2'], [$student->currentEnrollment->school_branch_id, $student->currentEnrollment->specialty_id, $student->currentEnrollment->school_academic_year_id]);
        $this->assertSame(['spec-2', 'batch-2', 'MN001'], [$student->specialty_id, $student->student_batch_id, $student->matricule]);

        $this->assertFalse(Student::inBranch('branch-1')->whereKey('ada')->exists(), 'No longer a student of branch 1');
        $this->assertTrue(Student::inBranch('branch-2')->whereKey('ada')->exists());
    }

    public function test_records_made_under_the_old_enrolment_stay_with_the_old_branch(): void
    {
        $this->actAs('1');
        $this->transfer()->assertOk();

        $this->assertDatabaseHas('tuition_fees', ['id' => 'fee-main', 'student_id' => 'ada', 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1', 'school_academic_year_id' => 'year-1', 'tution_fee_total' => 150000]);
        // The destination bills its own year, as registration does; the old fee is not moved or copied.
        $this->assertSame(['branch-1', 'branch-2'], DB::table('tuition_fees')->where('student_id', 'ada')->orderBy('school_branch_id')->pluck('school_branch_id')->all());

        // In the student app, the new branch shows only its own tuition.
        $this->activateStudent('ada', 'branch-2');
        Sanctum::actingAs(Student::find('ada'));
        $this->getJson('/api/v1/auth/student/me')
            ->assertOk()
            ->assertJsonPath('data.school_branch_id', 'branch-2')
            ->assertJsonPath('data.tuition_summary.total', 150000)
            ->assertJsonCount(1, 'data.tuition_fees');
    }

    public function test_the_student_acts_in_their_new_branch_only(): void
    {
        $this->actAs('1');
        $this->transfer()->assertOk();

        // An activation from the branch the student left opens nothing in the new one.
        $this->activateStudent('ada', 'branch-1');
        Sanctum::actingAs(Student::find('ada'));
        $this->getJson('/api/v1/auth/student/me')->assertStatus(403);

        $this->activateStudent('ada', 'branch-2');
        Sanctum::actingAs(Student::find('ada'));
        $this->getJson('/api/v1/auth/student/me')->assertOk()->assertJsonPath('data.school_branch_id', 'branch-2');
    }

    public function test_a_student_with_no_current_enrolment_is_refused(): void
    {
        $this->activateStudent('ada', 'branch-1');
        DB::table('student_enrollments')->where('student_id', 'ada')->update(['enrollment_status' => StudentEnrollment::WITHDRAWN, 'ended_at' => now()]);

        Sanctum::actingAs(Student::find('ada'));
        $this->getJson('/api/v1/auth/student/me')->assertStatus(403)->assertJsonPath('meta.error_code', 'NO_CURRENT_ENROLLMENT');

        DB::table('student_enrollments')->where('student_id', 'ada')->update(['enrollment_status' => StudentEnrollment::SUSPENDED, 'ended_at' => null]);
        Sanctum::actingAs(Student::find('ada'));
        $this->getJson('/api/v1/auth/student/me')->assertStatus(403)->assertJsonPath('meta.error_code', 'ENROLLMENT_SUSPENDED');
    }

    public function test_a_student_can_never_have_two_current_enrolments(): void
    {
        // The database refuses it...
        try {
            static::enrollStudent('ada', 'branch-2', ['id' => 'second', 'specialty_id' => 'spec-2']);
            $this->fail('A second current enrolment was accepted');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, StudentEnrollment::where('student_id', 'ada')->count());
        }

        // ...and so does enrolling someone who is already enrolled.
        $this->expectException(AppException::class);
        app(StudentEnrollmentService::class)->enroll(Student::find('ada'), 'branch-2', 'spec-2');
    }

    public function test_a_student_cannot_be_transferred_twice_from_the_same_enrolment(): void
    {
        $this->actAs('1');
        $this->transfer()->assertOk();

        // Branch 1 no longer has them, so it cannot ask again.
        $this->actAs('1');
        $this->postJson('/api/v1/student-transfer', ['student_id' => 'ada', 'to_school_branch_id' => 'branch-2', 'reason' => 'Again'])->assertStatus(404);
        $this->assertSame(1, StudentEnrollment::where('student_id', 'ada')->current()->count());
    }

    public function test_the_destination_and_placement_must_be_valid(): void
    {
        $this->actAs('1');
        $this->postJson('/api/v1/student-transfer', ['student_id' => 'ada', 'to_school_branch_id' => 'branch-1', 'reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('errors.title', 'Same Branch');
        $this->postJson('/api/v1/student-transfer', ['student_id' => 'ada', 'to_school_branch_id' => 'nowhere', 'reason' => 'x'])
            ->assertStatus(404)->assertJsonPath('errors.title', 'School Branch Not Found');

        $id = $this->requestTransfer();
        $this->approve($id, ['specialty_id' => 'spec-1'])->assertStatus(404)->assertJsonPath('errors.title', 'Specialty Not Found');
        $this->approve($id, ['school_academic_year_id' => 'year-1'])->assertStatus(422)->assertJsonPath('errors.title', 'Academic Year Not Compatible');
        $this->approve($id, ['school_academic_year_id' => 'year-2-old'])->assertStatus(422)->assertJsonPath('errors.title', 'Academic Year Ended');
        $this->approve($id, ['student_batch_id' => 'batch-1'])->assertStatus(404)->assertJsonPath('errors.title', 'Batch Not Found');
        $this->approve($id, ['effective_at' => '2027-02-01'])->assertStatus(422);
        $this->approve($id, ['effective_at' => '2026-08-01'])->assertStatus(422)->assertJsonPath('errors.title', 'Transfer Date Too Early');

        // Nothing happened, and the request can still be approved.
        $this->assertSame(1, StudentEnrollment::where('student_id', 'ada')->count());
        $this->assertSame(StudentEnrollment::ACTIVE, StudentEnrollment::find('enr-ada-branch-1')->enrollment_status);
        $this->assertDatabaseHas('student_transfer_requests', ['id' => $id, 'status' => 'pending']);

        // The receiving school places the student at any level it chooses.
        $this->approve($id, ['specialty_id' => 'spec-2b'])->assertOk();
        $this->assertSame('spec-2b', Student::find('ada')->specialty_id);
    }

    public function test_a_matricule_taken_in_the_destination_is_refused_and_nothing_changes(): void
    {
        static::insertStudents([
            'id' => 'bob', 'name' => 'Bob', 'first_name' => 'Bob', 'last_name' => 'B', 'email' => 'bob@x.com', 'password' => 'x', 'username' => 'bob',
            'matricule' => 'MN001', 'school_branch_id' => 'branch-2', 'specialty_id' => 'spec-2', 'guardian_id' => 'guardian-1',
            'student_batch_id' => 'batch-2', 'gender_id' => 'gender-1', 'relationship_id' => 'rel-1',
        ]);
        $id = $this->requestTransfer();

        $this->approve($id)->assertStatus(409)->assertJsonPath('errors.title', 'Matricule Already Used');
        $this->assertSame(StudentEnrollment::ACTIVE, StudentEnrollment::find('enr-ada-branch-1')->enrollment_status);
        $this->assertSame('spec-1', Student::find('ada')->specialty_id);

        $this->approve($id, ['matricule' => 'NT777'])->assertOk();
        $this->assertSame('NT777', Student::find('ada')->matricule);
    }

    public function test_a_failure_part_way_leaves_the_student_as_they_were(): void
    {
        // The new enrolment cannot be written: the transfer is rolled back as a whole.
        StudentEnrollment::creating(fn() => throw new \RuntimeException('disk full'));
        $this->actAs('1');

        try {
            app(StudentEnrollmentService::class)->transfer(Student::inBranch('branch-1')->find('ada'), 'branch-1', [
                'school_branch_id' => 'branch-2', 'specialty_id' => 'spec-2', 'student_batch_id' => 'batch-2',
            ]);
            $this->fail('The transfer did not fail');
        } catch (\RuntimeException) {
        }

        $old = StudentEnrollment::find('enr-ada-branch-1');
        $this->assertSame([StudentEnrollment::ACTIVE, null], [$old->enrollment_status, $old->ended_at]);
        $this->assertSame(1, StudentEnrollment::where('student_id', 'ada')->count());
        $this->assertSame(['spec-1', 'batch-1'], [Student::find('ada')->specialty_id, Student::find('ada')->student_batch_id]);
    }

    public function test_the_history_lists_every_enrolment_oldest_first(): void
    {
        $this->actAs('1');
        $this->transfer()->assertOk();

        // The old branch still sees the student's history.
        $this->actAs('1');
        $this->getJson('/api/v1/student/ada/enrollments')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.school_branch.name', 'Main')
            ->assertJsonPath('data.0.status', 'transferred')
            ->assertJsonPath('data.0.enrolled_at', '2026-09-05')
            ->assertJsonPath('data.0.academic_year.name', '2026/2027')
            ->assertJsonPath('data.0.specialty.level_name', 'Level 100')
            ->assertJsonPath('data.1.school_branch.name', 'North')
            ->assertJsonPath('data.1.is_current', true);

        // So does the new one, and the student themselves.
        $this->actAs('2');
        $this->getJson('/api/v1/student/ada/enrollments')->assertOk()->assertJsonCount(2, 'data');

        $this->activateStudent('ada', 'branch-2');
        Sanctum::actingAs(Student::find('ada'));
        $this->getJson('/api/v1/student/ada/enrollments')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_promotion_and_a_new_academic_year_are_new_enrolments(): void
    {
        $service = app(StudentEnrollmentService::class);

        $service->progress(Student::find('ada'), 'spec-1b');
        $student = Student::find('ada');
        $this->assertSame(['completed', 'active'], $student->enrollments()->pluck('enrollment_status')->all());
        $this->assertSame(['spec-1', 'spec-1b'], $student->enrollments()->pluck('specialty_id')->all());
        $this->assertSame('spec-1b', $student->specialty_id);

        // The next level's year becoming known fills in the new enrolment rather than adding one.
        DB::table('school_academic_years')->insert(['id' => 'year-1b', 'specialty_id' => 'spec-1b', 'school_branch_id' => 'branch-1', 'system_academic_year_id' => 'sys-26', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31']);
        $service->progress($student, 'spec-1b', 'year-1b');
        $this->assertSame('year-1b', $student->fresh()->currentEnrollment->school_academic_year_id);
        $this->assertNotNull(StudentEnrollment::find('enr-ada-branch-1')->ended_at, 'The level 100 enrolment stays completed');
        $this->assertSame(2, $student->enrollments()->count());
    }

    public function test_an_admin_correction_updates_the_current_enrolment_in_place(): void
    {
        $this->actAs('1');
        $this->putJson('/api/v1/student/ada', ['specialty_id' => 'spec-1b'])->assertOk();

        $this->assertSame(1, StudentEnrollment::where('student_id', 'ada')->count());
        $this->assertSame('spec-1b', StudentEnrollment::find('enr-ada-branch-1')->specialty_id);
    }

    public function test_other_schools_and_other_students_cannot_reach_a_student(): void
    {
        // An admin of another school: not their student, not their history, not their transfer.
        $this->actAs('x');
        $this->getJson('/api/v1/student/ada/enrollments')->assertStatus(404);
        $this->getJson('/api/v1/student/ada')->assertJsonPath('data', null);
        $this->postJson('/api/v1/student-transfer', ['student_id' => 'ada', 'to_school_branch_id' => 'branch-x', 'reason' => 'x'])->assertStatus(404);

        // An admin of the other branch of the same school cannot pull the student across either.
        $this->actAs('2');
        $this->postJson('/api/v1/student-transfer', ['student_id' => 'ada', 'to_school_branch_id' => 'branch-2', 'reason' => 'x'])->assertStatus(404);

        // A request to North is not another school's to see or decide.
        $id = $this->requestTransfer();
        $this->approve($id, ['specialty_id' => 'spec-x', 'student_batch_id' => 'batch-x'], 'x')->assertStatus(404);
        $this->getJson("/api/v1/student-transfer/{$id}")->assertStatus(404);
        $this->getJson('/api/v1/student/ada/enrollments')->assertStatus(404);

        // A student sees their own history only, and cannot transfer anyone.
        static::insertStudents([
            'id' => 'bob', 'name' => 'Bob', 'first_name' => 'Bob', 'last_name' => 'B', 'email' => 'bob@x.com', 'password' => 'x', 'username' => 'bob',
            'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1', 'guardian_id' => 'guardian-1', 'student_batch_id' => 'batch-1',
            'gender_id' => 'gender-1', 'relationship_id' => 'rel-1',
        ]);
        $this->activateStudent('bob', 'branch-1');
        Sanctum::actingAs(Student::find('bob'));
        $this->getJson('/api/v1/student/ada/enrollments')->assertStatus(403);
        // Admin-only routes refuse any other token (CheckSchoolAdminAccountStatus).
        $this->postJson('/api/v1/student-transfer', ['student_id' => 'ada', 'to_school_branch_id' => 'branch-2', 'reason' => 'x'])->assertStatus(401);
        $this->postJson("/api/v1/student-transfer/{$id}/approve", ['specialty_id' => 'spec-2', 'student_batch_id' => 'batch-2'])->assertStatus(401);

        $this->assertSame(1, StudentEnrollment::where('student_id', 'ada')->count());
    }
}
