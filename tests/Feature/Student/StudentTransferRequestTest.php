<?php

namespace Tests\Feature\Student;

use App\Jobs\NotificationJobs\SendAdminActivityNotificationJob;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Student\StudentEnrollment;
use App\Models\Student\StudentTransferRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Transfer requests: the student's branch asks, the receiving branch (of the
 * same school or another) reviews the student's full record and approves,
 * placing them, or rejects with a reason; the asking branch can cancel.
 *
 * Greenfield College has branches Main (1) and North (2); Bright Future
 * Institute has branch X. Ada studies at Main and owes 150,000 there.
 */
class StudentTransferRequestTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/student-transfer';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-01 10:00:00');
        Notification::fake();

        DB::table('schools')->insert([
            ['id' => 'school-1', 'name' => 'Greenfield College', 'type' => 'private', 'country_id' => 'cm'],
            ['id' => 'school-2', 'name' => 'Bright Future Institute', 'type' => 'private', 'country_id' => 'cm'],
        ]);
        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN', 'city' => 'Buea'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'North', 'abbreviation' => 'NT', 'city' => 'Bamenda'],
            ['id' => 'branch-x', 'school_id' => 'school-2', 'name' => 'Douala Campus', 'abbreviation' => 'BF', 'city' => 'Douala'],
        ]);
        DB::table('levels')->insert(['id' => 'level-1', 'name' => 'Level 100', 'level' => '100', 'program_name' => 'HND', 'level_type_id' => 'lt-1']);
        $specialty = ['registration_fee' => 0, 'school_fee' => 150000, 'department_id' => 'dept', 'status' => 'active', 'level_id' => 'level-1'];
        DB::table('specialties')->insert([
            $specialty + ['id' => 'spec-1', 'specialty_name' => 'Software Engineering', 'school_branch_id' => 'branch-1'],
            $specialty + ['id' => 'spec-2', 'specialty_name' => 'Software Engineering', 'school_branch_id' => 'branch-2'],
            $specialty + ['id' => 'spec-x', 'specialty_name' => 'Computer Science', 'school_branch_id' => 'branch-x'],
        ]);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        $year = ['system_academic_year_id' => 'sys-26', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31'];
        DB::table('school_academic_years')->insert([
            $year + ['id' => 'year-1', 'specialty_id' => 'spec-1', 'school_branch_id' => 'branch-1'],
            $year + ['id' => 'year-2', 'specialty_id' => 'spec-2', 'school_branch_id' => 'branch-2'],
            $year + ['id' => 'year-x', 'specialty_id' => 'spec-x', 'school_branch_id' => 'branch-x'],
        ]);
        foreach (['1', '2', 'x'] as $branch) {
            DB::table('student_batches')->insert(['id' => "batch-$branch", 'name' => "Intake $branch", 'description' => 'x', 'status' => 'active', 'school_branch_id' => "branch-$branch"]);
            DB::table('school_admins')->insert([
                'id' => "admin-$branch", 'first_name' => 'A', 'last_name' => $branch, 'name' => "Admin $branch", 'email' => "admin-$branch@x.com",
                'password' => 'x', 'username' => "admin-$branch", 'school_branch_id' => "branch-$branch",
            ]);
        }
        DB::table('parents')->insert(['id' => 'guardian-1', 'name' => 'Paul Parent', 'address' => 'Molyko', 'phone' => '670000000', 'school_branch_id' => 'branch-1']);
        DB::table('stu_par_relationships')->insert(['id' => 'rel-1', 'name' => 'Father', 'status' => 'active']);
        DB::table('genders')->insert(['id' => 'gender-1', 'name' => 'Female', 'status' => 'active']);

        static::insertStudents([
            'id' => 'ada', 'name' => 'Ada Nkeng', 'first_name' => 'Ada', 'last_name' => 'Nkeng', 'email' => 'ada@x.com', 'DOB' => '2007-03-02',
            'password' => 'x', 'username' => 'ada', 'matricule' => 'MN001', 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1',
            'school_academic_year_id' => 'year-1', 'guardian_id' => 'guardian-1', 'student_batch_id' => 'batch-1', 'gender_id' => 'gender-1',
            'relationship_id' => 'rel-1', 'created_at' => '2026-09-05 08:00:00',
        ]);
        DB::table('student_enrollments')->where('student_id', 'ada')->update(['enrolled_at' => '2026-09-05 08:00:00', 'school_academic_year_id' => 'year-1']);
        DB::table('tuition_fees')->insert(['id' => 'fee-main', 'student_id' => 'ada', 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1', 'school_academic_year_id' => 'year-1', 'tution_fee_total' => 150000]);

        // A first semester result and a resit at Main, for the receiving school to review.
        DB::table('semesters')->insert(['id' => 'sem-1', 'name' => 'First Semester', 'count' => 1, 'program_name' => 'HND']);
        DB::table('exam_types')->insert(['id' => 'type-1', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'HND', 'semester_id' => 'sem-1']);
        DB::table('exams')->insert(['id' => 'exam-1', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'type-1', 'school_year_id' => 'year-1', 'start_date' => '2026-12-01']);
        DB::table('student_results')->insert([
            'id' => 'result-1', 'gpa' => 3.2, 'total_score' => 64, 'exam_status' => 'passed', 'score_details' => '[]', 'student_id' => 'ada',
            'specialty_id' => 'spec-1', 'student_batch_id' => 'batch-1', 'level_id' => 'level-1', 'exam_id' => 'exam-1', 'school_branch_id' => 'branch-1',
        ]);
        DB::table('courses')->insert(['id' => 'course-1', 'course_code' => 'SWE101', 'course_title' => 'Programming I', 'credit' => 4, 'school_branch_id' => 'branch-1', 'semester_id' => 'sem-1']);
        DB::table('student_resits')->insert(['id' => 'resit-1', 'school_branch_id' => 'branch-1', 'course_id' => 'course-1', 'exam_id' => 'exam-1', 'student_id' => 'ada', 'payment_status' => 'unpaid', 'fee' => 5000]);
    }

    private function actAs(string $branch): void
    {
        $admin = Schooladmin::find("admin-$branch");
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function request(string $to, string $as = '1')
    {
        $this->actAs($as);

        return $this->postJson(self::URL, ['student_id' => 'ada', 'to_school_branch_id' => $to, 'reason' => 'The family is moving to Douala.']);
    }

    private function payTuition(): void
    {
        DB::table('tuition_fee_transactions')->insert(['id' => 'tx-1', 'transaction_id' => 'T1', 'amount' => 150000, 'payment_method' => 'cash', 'school_branch_id' => 'branch-1', 'tuition_id' => 'fee-main']);
    }

    private function setBlockWhenOwed(bool $on): void
    {
        DB::table('setting_categories')->insert(['id' => 'cat-transfer', 'name' => 'Student Transfer Settings', 'key' => 'setting.category.student_transfer']);
        DB::table('setting_definations')->insert([
            'id' => 'def-transfer', 'name' => 'Block Transfers to Other Schools While Tuition Is Owed', 'key' => 'transfer.block_when_tuition_owed',
            'data_type' => 'boolean', 'default_value' => 'true', 'setting_category_id' => 'cat-transfer',
        ]);
        DB::table('school_branch_settings')->insert(['id' => 'set-1', 'school_branch_id' => 'branch-1', 'setting_defination_id' => 'def-transfer', 'value' => json_encode($on)]);
    }

    public function test_destinations_are_searched_by_school_or_branch_name(): void
    {
        $this->actAs('1');

        $all = $this->getJson(self::URL . '/destinations')->assertOk()->json('data');
        $this->assertSame(['branch-2', 'branch-x'], array_column($all, 'id'), 'Other branches, this school first; never your own');
        $this->assertSame([true, false], array_column($all, 'same_school'));

        $this->getJson(self::URL . '/destinations?search=bright')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.school_name', 'Bright Future Institute')
            ->assertJsonPath('data.0.name', 'Douala Campus')
            ->assertJsonPath('data.0.city', 'Douala');
        $this->getJson(self::URL . '/destinations?search=North')->assertOk()->assertJsonPath('data.0.id', 'branch-2');
    }

    public function test_unpaid_tuition_blocks_a_request_to_another_school_by_default(): void
    {
        $this->actAs('1');
        $this->getJson(self::URL . '/eligibility/ada')
            ->assertOk()
            ->assertJsonPath('data.tuition_owed', 150000)
            ->assertJsonPath('data.blocks_other_schools', true);

        $this->request('branch-x')->assertStatus(409)->assertJsonPath('errors.title', 'Tuition Fees Owed');
        $this->assertSame(0, StudentTransferRequest::count());

        // Once paid, it can be sent.
        $this->payTuition();
        $this->request('branch-x')->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.same_school', false);
    }

    public function test_the_school_can_turn_the_block_off(): void
    {
        $this->setBlockWhenOwed(false);

        $this->request('branch-x')->assertCreated();
        $this->actAs('1');
        $this->getJson(self::URL . '/eligibility/ada')->assertJsonPath('data.blocks_other_schools', false);
    }

    public function test_unpaid_tuition_never_blocks_a_move_between_branches_of_the_school(): void
    {
        $this->request('branch-2')->assertCreated()->assertJsonPath('data.same_school', true);
    }

    public function test_a_student_has_one_pending_request_at_a_time(): void
    {
        $this->request('branch-2')->assertCreated();

        $this->payTuition();
        $this->request('branch-x')->assertStatus(409)->assertJsonPath('errors.title', 'Transfer Already Requested');
        $this->actAs('1');
        $this->getJson(self::URL . '/eligibility/ada')->assertJsonPath('data.pending_request_id', StudentTransferRequest::value('id'));
    }

    public function test_the_receiving_school_sees_the_students_full_record_and_its_placement_options(): void
    {
        $this->payTuition();
        $id = $this->request('branch-x')->json('data.id');

        $this->actAs('x');
        $this->getJson(self::URL . '?direction=incoming')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.student.name', 'Ada Nkeng')
            ->assertJsonPath('data.0.from_school_branch.school_name', 'Greenfield College')
            ->assertJsonPath('data.0.from_placement.specialty', 'Software Engineering')
            ->assertJsonPath('data.0.reason', 'The family is moving to Douala.')
            ->assertJsonPath('data.0.requested_by', 'Admin 1');

        $this->getJson(self::URL . "/{$id}")
            ->assertOk()
            ->assertJsonPath('data.direction', 'incoming')
            ->assertJsonPath('data.dossier.profile.date_of_birth', '2007-03-02')
            ->assertJsonPath('data.dossier.profile.gender', 'Female')
            ->assertJsonPath('data.dossier.current.school_name', 'Greenfield College')
            ->assertJsonPath('data.dossier.current.academic_year', '2026/2027')
            ->assertJsonPath('data.dossier.guardian.name', 'Paul Parent')
            ->assertJsonPath('data.dossier.guardian.relationship', 'Father')
            ->assertJsonPath('data.dossier.enrollments.0.school_branch.name', 'Main')
            ->assertJsonPath('data.dossier.results.0.exam', 'First Semester Exam')
            ->assertJsonPath('data.dossier.results.0.semester', 'First Semester')
            ->assertJsonPath('data.dossier.results.0.gpa', 3.2)
            ->assertJsonPath('data.dossier.results.0.school_branch', 'Main')
            ->assertJsonPath('data.dossier.resits.0.course_code', 'SWE101')
            ->assertJsonPath('data.dossier.fees.tuition.0.total', 150000)
            ->assertJsonPath('data.dossier.fees.tuition.0.owed', 0)
            ->assertJsonPath('data.placement_options.specialties.0.id', 'spec-x')
            ->assertJsonPath('data.placement_options.specialties.0.academic_years.0.id', 'year-x')
            ->assertJsonPath('data.placement_options.batches.0.id', 'batch-x');

        // It can also read the enrolment history while the request is pending.
        $this->getJson('/api/v1/student/ada/enrollments')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_approving_moves_the_student_to_the_other_school(): void
    {
        Queue::fake();
        $this->payTuition();
        $id = $this->request('branch-x')->json('data.id');
        Queue::assertPushed(SendAdminActivityNotificationJob::class, fn($job) => $job->schoolBranchId === 'branch-x' && $job->activity->type === 'student_transfer_requested');

        $this->actAs('x');
        $this->postJson(self::URL . "/{$id}/approve", ['specialty_id' => 'spec-x', 'student_batch_id' => 'batch-x', 'matricule' => 'BF2026'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decided_by', 'Admin x')
            ->assertJsonPath('data.to_placement.specialty', 'Computer Science')
            ->assertJsonPath('data.to_placement.academic_year', '2026/2027');
        Queue::assertPushed(SendAdminActivityNotificationJob::class, fn($job) => $job->schoolBranchId === 'branch-1' && $job->activity->type === 'student_transfer_approved');

        $student = Student::find('ada');
        $this->assertSame(['branch-x', 'spec-x', 'batch-x', 'BF2026'], [$student->school_branch_id, $student->specialty_id, $student->student_batch_id, $student->matricule]);
        $this->assertSame(['transferred', 'active'], $student->enrollments()->pluck('enrollment_status')->all());
        $this->assertSame($student->currentEnrollment->id, StudentTransferRequest::find($id)->to_enrollment_id);

        // The guardian is now a guardian of the new school too; the original stays with Main.
        $guardian = DB::table('parents')->where('id', $student->guardian_id)->first();
        $this->assertSame(['branch-x', 'Paul Parent', '670000000'], [$guardian->school_branch_id, $guardian->name, $guardian->phone]);
        $this->assertDatabaseHas('parents', ['id' => 'guardian-1', 'school_branch_id' => 'branch-1']);

        // Main's records stay at Main.
        $this->assertDatabaseHas('student_results', ['id' => 'result-1', 'school_branch_id' => 'branch-1']);
        $this->assertDatabaseHas('tuition_fees', ['id' => 'fee-main', 'school_branch_id' => 'branch-1']);

        // Both schools see the full history.
        $this->getJson('/api/v1/student/ada/enrollments')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.school_branch.name', 'Main');
        $this->actAs('1');
        $this->getJson('/api/v1/student/ada/enrollments')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.school_branch.name', 'Douala Campus');
        $this->getJson(self::URL . '?direction=outgoing&status=approved')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_rejecting_needs_a_reason_and_leaves_the_student_in_place(): void
    {
        $id = $this->request('branch-2')->json('data.id');

        // Only the receiving branch decides.
        $this->postJson(self::URL . "/{$id}/reject", ['note' => 'x'])->assertStatus(403);
        $this->postJson(self::URL . "/{$id}/approve", ['specialty_id' => 'spec-2', 'student_batch_id' => 'batch-2'])->assertStatus(403);

        $this->actAs('2');
        $this->postJson(self::URL . "/{$id}/reject", [])->assertStatus(422);
        $this->postJson(self::URL . "/{$id}/reject", ['note' => 'We have no place left in Level 100.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.decision_note', 'We have no place left in Level 100.');

        $this->assertSame('branch-1', Student::find('ada')->school_branch_id);
        $this->assertSame(1, StudentEnrollment::where('student_id', 'ada')->count());

        // Decided: it cannot be approved any more, and its record is no longer shared.
        $this->postJson(self::URL . "/{$id}/approve", ['specialty_id' => 'spec-2', 'student_batch_id' => 'batch-2'])->assertStatus(409);
        $this->getJson(self::URL . "/{$id}")->assertOk()->assertJsonPath('data.dossier', null);
        $this->getJson('/api/v1/student/ada/enrollments')->assertStatus(404);

        // A new request can be sent.
        $this->request('branch-2')->assertCreated();
    }

    public function test_only_the_asking_branch_can_cancel_a_pending_request(): void
    {
        $id = $this->request('branch-2')->json('data.id');

        $this->actAs('2');
        $this->postJson(self::URL . "/{$id}/cancel")->assertStatus(403);

        $this->actAs('1');
        $this->postJson(self::URL . "/{$id}/cancel", ['note' => 'The family stays.'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson(self::URL . "/{$id}/cancel")->assertStatus(409);

        $this->actAs('2');
        $this->postJson(self::URL . "/{$id}/approve", ['specialty_id' => 'spec-2', 'student_batch_id' => 'batch-2'])->assertStatus(409);
        $this->assertSame('branch-1', Student::find('ada')->school_branch_id);
    }

    public function test_a_request_is_only_visible_to_the_two_branches(): void
    {
        $id = $this->request('branch-2')->json('data.id');

        $this->actAs('x');
        $this->getJson(self::URL . "/{$id}")->assertStatus(404);
        $this->getJson(self::URL . '?direction=incoming')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::URL . '?direction=outgoing')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::URL . "/{$id}/reject", ['note' => 'x'])->assertStatus(404);
        $this->getJson('/api/v1/student/ada/enrollments')->assertStatus(404);

        $this->actAs('1');
        $this->getJson(self::URL . "/{$id}")->assertOk()->assertJsonPath('data.direction', 'outgoing')->assertJsonPath('data.placement_options', null);
    }

    public function test_the_request_fails_if_the_student_left_the_branch_meanwhile(): void
    {
        $id = $this->request('branch-2')->json('data.id');
        DB::table('student_enrollments')->where('student_id', 'ada')->update(['enrollment_status' => StudentEnrollment::WITHDRAWN, 'ended_at' => now()]);

        $this->actAs('2');
        $this->postJson(self::URL . "/{$id}/approve", ['specialty_id' => 'spec-2', 'student_batch_id' => 'batch-2'])->assertStatus(404);
        $this->assertDatabaseHas('student_transfer_requests', ['id' => $id, 'status' => 'pending']);
    }
}
