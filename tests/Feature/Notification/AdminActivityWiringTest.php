<?php

namespace Tests\Feature\Notification;

use App\Models\Schooladmin;
use App\Services\Hall\HallService;
use App\Services\Parent\ParentService;
use App\Services\SchoolAdmin\SchoolAdminService;
use App\Services\SchoolExpenses\ExpenseService;
use App\Services\Specialty\SpecialtyService;
use App\Services\StudentBatch\StudentBatchService;
use App\Services\Teacher\TeacherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The admin features beyond departments send their in-app notification with
 * wording specific to them (one check per feature).
 */
class AdminActivityWiringTest extends TestCase
{
    use RefreshDatabase;

    private object $school;
    private Schooladmin $actor;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('countries')->insert(['id' => 'cm', 'country' => 'Cameroon', 'code' => 'CM', 'currency' => 'XAF', 'official_language' => 'en']);
        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'School', 'type' => 'private', 'country_id' => 'cm']);
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert([
            ['id' => 'actor', 'first_name' => 'Fon', 'last_name' => 'Nathalie', 'name' => 'Fon Nathalie', 'email' => 'a@example.com', 'password' => 'x', 'username' => 'a', 'school_branch_id' => 'branch-1'],
            ['id' => 'super', 'first_name' => 'Ade', 'last_name' => 'Kum', 'name' => 'Ade Kum', 'email' => 's@example.com', 'password' => 'x', 'username' => 's', 'school_branch_id' => 'branch-1'],
        ]);
        DB::table('roles')->insert(['uuid' => (string) Str::uuid(), 'name' => 'schoolSuperAdmin', 'guard_name' => 'schooladmin']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Schooladmin::find('super')->assignRole('schoolSuperAdmin');

        $this->actor = Schooladmin::find('actor');
        $this->school = (object) ['id' => 'branch-1'];
    }

    private function bodyFor(string $type): string
    {
        $row = DB::table('notifications')->where('type', $type)->where('notifiable_id', 'super')->sole();

        return json_decode($row->data, true)['body'];
    }

    public function test_halls(): void
    {
        $service = app(HallService::class);
        $hall = $service->createHall($this->school, ['name' => 'Hall A', 'capacity' => 120], $this->actor);
        $service->bulkDeactivateHall($this->school, [['hall_id' => $hall->id]], $this->actor);

        $this->assertSame('Fon Nathalie created the hall **Hall A**. It can now be used for classes and exams.', $this->bodyFor('hall_created'));
        $this->assertStringStartsWith('Fon Nathalie deactivated the hall **Hall A**.', $this->bodyFor('hall_deactivated'));
    }

    public function test_student_batches_and_parents(): void
    {
        app(StudentBatchService::class)->createStudentBatch(['name' => '2026 Intake', 'description' => 'First years'], $this->school, $this->actor);
        app(ParentService::class)->createParent(['name' => 'Mbah John', 'address' => 'Bamenda', 'phone' => '6', 'preferred_language' => 'en', 'preferred_contact_method' => 'phone'], $this->school, $this->actor);

        $this->assertSame('Fon Nathalie created the student batch **2026 Intake**. Students can now be added to it.', $this->bodyFor('student_batch_created'));
        $this->assertSame('Fon Nathalie created the parent **Mbah John**. They can now be linked to their children.', $this->bodyFor('parent_created'));
    }

    public function test_expenses_show_the_amount_category_and_date(): void
    {
        DB::table('expense_categories')->insert(['id' => 'c-1', 'name' => 'Stationery', 'status' => 'active', 'school_branch_id' => 'branch-1']);

        app(ExpenseService::class)->createExpenses(['expenses_category_id' => 'c-1', 'date' => '2026-12-05', 'amount' => 50000], $this->school, $this->actor);
        app(ExpenseService::class)->deleteExpenses($this->school, DB::table('school_expenses')->value('id'), $this->actor);

        $this->assertSame('Fon Nathalie recorded a new expense: **50,000 XAF – Stationery, 5 Dec 2026**. It is now included in your expense reports.', $this->bodyFor('expense_created'));
        $this->assertSame('Fon Nathalie deleted the expense **50,000 XAF – Stationery, 5 Dec 2026**. It no longer counts towards your expense totals.', $this->bodyFor('expense_deleted'));
    }

    public function test_teachers_and_admins(): void
    {
        DB::table('teachers')->insert(['id' => 't-1', 'name' => 'Tabi Grace', 'first_name' => 'Tabi', 'last_name' => 'Grace', 'email' => 't@example.com', 'password' => 'x', 'username' => 't', 'gender_id' => 'g', 'school_branch_id' => 'branch-1']);
        app(TeacherService::class)->deactivateTeacher('t-1', $this->school, $this->actor);
        app(SchoolAdminService::class)->bulkActivateSchoolAdmin([], $this->school, $this->actor);
        app(SchoolAdminService::class)->bulkDeactivateSchoolAdmin([['school_admin_id' => 'super']], $this->school, $this->actor);

        $this->assertSame('Fon Nathalie deactivated the teacher **Tabi Grace**. They can no longer sign in until they are activated again.', $this->bodyFor('teacher_deactivated'));
        $this->assertSame(0, DB::table('notifications')->where('type', 'school_admin_activated')->count(), 'Nothing happened, nothing is sent.');
        $this->assertSame(['actor'], DB::table('notifications')->where('type', 'school_admin_deactivated')->pluck('notifiable_id')->all(), 'A deactivated admin can no longer sign in, so is not notified.');
    }

    public function test_specialties_name_their_level(): void
    {
        DB::table('levels')->insert(['id' => 'lvl-2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'l2', 'level_type_id' => 't']);
        DB::table('specialties')->insert(['id' => 'sp-1', 'specialty_name' => 'Computer Science', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-2']);

        app(SpecialtyService::class)->deactivateSpecialty('sp-1', $this->school, $this->actor);

        $this->assertSame(
            'Fon Nathalie deactivated the specialty **Computer Science (Level 200)**. No new students can be enrolled in it until it is activated again.',
            $this->bodyFor('specialty_deactivated')
        );
    }
}
