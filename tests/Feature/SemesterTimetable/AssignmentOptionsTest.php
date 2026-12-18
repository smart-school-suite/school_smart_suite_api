<?php

namespace Tests\Feature\SemesterTimetable;

use App\Services\SemesterTimetable\AssignmentOptionService;
use App\Services\SemesterTimetable\Support\ActiveCommitments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Lessons offered for a requested assignment: per period, each course of the
 * class with one of its teachers and a usable hall, all free then.
 */
class AssignmentOptionsTest extends TestCase
{
    use RefreshDatabase;

    /** Lessons elsewhere and joint course slots, as ActiveCommitments would return them. */
    private array $lessons = [];
    private array $joint = [];

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('period_durations')->insert(['id' => 'pd', 'name' => '1 hour', 'key' => '60', 'minutes' => 60, 'type_id' => 'pt']);
        DB::table('specialties')->insert(['id' => 'swe', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'b', 'department_id' => 'd', 'level_id' => 'l']);
        DB::table('school_academic_years')->insert(['id' => 'sy', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01', 'specialty_id' => 'swe', 'system_academic_year_id' => 'say', 'school_branch_id' => 'b']);
        DB::table('school_semesters')->insert(['id' => 'ss', 'start_date' => '2026-09-01', 'end_date' => '2099-01-31', 'semester_id' => 'sem1', 'school_year_id' => 'sy', 'school_branch_id' => 'b']);
        DB::table('hall_types')->insert(['id' => 'ht', 'name' => 'Lecture', 'key' => 'lecture.hall']);

        $test = $this;
        $this->app->instance(ActiveCommitments::class, new class($test) extends ActiveCommitments {
            public function __construct(private AssignmentOptionsTest $test) {}

            public function timetableLessons(string $schoolBranchId, ?string $exceptSemesterId = null, ?string $onlySemesterId = null, ?string $day = null, array $teacherIds = [], array $hallIds = [], array $exceptSemesterIds = []): Collection
            {
                return collect($this->test->lessons())
                    ->map(fn(array $slot) => ActiveCommitments::normalize(['hall_id' => null, 'teacher_id' => null, ...$slot, 'day' => $day, 'source' => 'Other timetable'], 'regular'));
            }

            public function jointCourseSlots(string $schoolBranchId, ?string $sharedWithSemesterId = null, ?string $day = null, array $teacherIds = [], array $hallIds = [], bool $onlySharedWithSemester = false): Collection
            {
                return collect($this->test->joint())
                    ->filter(fn(array $slot) => !$onlySharedWithSemester || $slot['shared'])
                    ->map(fn(array $slot) => [...ActiveCommitments::normalize(['hall_id' => null, 'teacher_id' => null, ...$slot, 'day' => $day, 'source' => 'Joint course'], 'joint'), 'shared_with_semester' => $slot['shared']]);
            }
        });
    }

    public function lessons(): array
    {
        return $this->lessons;
    }

    public function joint(): array
    {
        return $this->joint;
    }

    private function teacher(string $id, string $status = 'active', bool $inSpecialty = true): void
    {
        DB::table('teachers')->insert(['id' => $id, 'name' => "Teacher {$id}", 'first_name' => 'T', 'last_name' => $id, 'password' => 'x', 'email' => "{$id}@example.test", 'username' => $id, 'gender_id' => 'g', 'status' => $status, 'school_branch_id' => 'b']);
        if ($inSpecialty) {
            DB::table('teacher_specialty_preferences')->insert(['id' => "tsp-{$id}", 'teacher_id' => $id, 'specialty_id' => 'swe', 'school_branch_id' => 'b']);
        }
    }

    private function course(string $id, string $title, array $teacherIds, array $alsoFor = [], string $status = 'active'): void
    {
        DB::table('courses')->insert(['id' => $id, 'course_code' => strtoupper($id), 'course_title' => $title, 'credit' => 3, 'status' => $status, 'semester_id' => 'sem1', 'school_branch_id' => 'b']);
        foreach (['swe', ...$alsoFor] as $specialty) {
            DB::table('course_specialties')->insert(['id' => "cs-{$id}-{$specialty}", 'course_id' => $id, 'specialty_id' => $specialty, 'school_branch_id' => 'b']);
        }
        foreach ($teacherIds as $teacherId) {
            DB::table('teacher_course_preferences')->insert(['id' => "tc-{$id}-{$teacherId}", 'teacher_id' => $teacherId, 'course_id' => $id, 'school_branch_id' => 'b']);
        }
    }

    private function hall(string $id, string $status = 'available', bool $typed = true, bool $assigned = true): void
    {
        DB::table('halls')->insert(['id' => $id, 'name' => "Hall {$id}", 'capacity' => 50, 'status' => $status, 'school_branch_id' => 'b']);
        if ($typed) {
            DB::table('school_hall_types')->insert(['id' => "sht-{$id}", 'hall_id' => $id, 'hall_type_id' => 'ht', 'school_branch_id' => 'b']);
        }
        if ($assigned) {
            DB::table('specialty_halls')->insert(['id' => "sh-{$id}", 'specialty_id' => 'swe', 'level_id' => 'l', 'hall_id' => $id, 'school_branch_id' => 'b']);
        }
    }

    private function assignmentOptions(): array
    {
        return app(AssignmentOptionService::class)->options((object) ['id' => 'b'], [
            'school_semester_id' => 'ss', 'day' => 'monday', 'period_duration_id' => 'pd', 'start_time' => '08:00', 'end_time' => '10:00',
        ]);
    }

    /** "course:teacher:hall" ids of a period's options. */
    private function ids(array $result, string $start): array
    {
        $period = collect($result['periods'])->firstWhere('start_time', $start);

        return array_column($period['options'], 'id');
    }

    public function test_every_course_teacher_and_hall_free_together_is_offered(): void
    {
        $this->teacher('t1');
        $this->teacher('t2');
        $this->course('c1', 'Algorithms', ['t1']);
        $this->course('c2', 'Databases', ['t2']);
        $this->hall('h1');
        $this->hall('h2');
        // t1 teaches elsewhere at 08:00, h2 is in use at 09:00.
        $this->lessons = [
            ['teacher_id' => 't1', 'start_time' => '08:00', 'end_time' => '09:00'],
            ['hall_id' => 'h2', 'start_time' => '09:00', 'end_time' => '10:00'],
        ];

        $result = $this->assignmentOptions();

        $this->assertSame(['c2:t2:h1', 'c2:t2:h2'], $this->ids($result, '08:00'));
        $this->assertSame(['c1:t1:h1', 'c2:t2:h1'], $this->ids($result, '09:00'));
        $this->assertSame(4, $result['summary']['option_count']);
        $option = collect($result['periods'])->firstWhere('start_time', '09:00')['options'][0];
        $this->assertSame(['Algorithms', 'C1', 'Teacher t1', 'Hall h1', ['Lecture']], [
            $option['course']['name'], $option['course']['code'], $option['teacher']['name'], $option['hall']['name'], $option['hall']['types'],
        ]);
    }

    public function test_only_what_generation_would_use_is_offered(): void
    {
        $this->teacher('t1');
        $this->teacher('off', status: 'inactive');
        $this->teacher('outside', inSpecialty: false);
        $this->course('c1', 'Algorithms', ['t1', 'off', 'outside']);
        $this->course('joint', 'Maths', ['t1'], alsoFor: ['other']);
        $this->course('old', 'Old course', ['t1'], status: 'inactive');
        $this->hall('h1');
        $this->hall('closed', status: 'unavailable');
        $this->hall('untyped', typed: false);
        $this->hall('elsewhere', assigned: false);

        $this->assertSame(['c1:t1:h1'], $this->ids($this->assignmentOptions(), '08:00'));
    }

    public function test_a_period_of_a_shared_joint_course_offers_nothing(): void
    {
        $this->teacher('t1');
        $this->course('c1', 'Algorithms', ['t1']);
        $this->hall('h1');
        $this->joint = [['course_name' => 'Maths', 'start_time' => '08:00', 'end_time' => '09:00', 'shared' => true]];

        $result = $this->assignmentOptions();

        $period = collect($result['periods'])->firstWhere('start_time', '08:00');
        $this->assertSame([], $period['options']);
        $this->assertStringContainsString('Maths', $period['reasons'][0]);
        $this->assertSame(['c1:t1:h1'], $this->ids($result, '09:00'));
    }

    public function test_without_halls_nothing_is_offered_and_it_says_why(): void
    {
        $this->teacher('t1');
        $this->course('c1', 'Algorithms', ['t1']);

        $result = $this->assignmentOptions();

        $this->assertSame(0, $result['summary']['option_count']);
        $this->assertStringContainsString('No usable hall', $result['summary']['message']);
    }
}
