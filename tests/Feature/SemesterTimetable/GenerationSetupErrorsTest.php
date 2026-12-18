<?php

namespace Tests\Feature\SemesterTimetable;

use App\Exceptions\AppException;
use App\Jobs\SemesterTimetable\Concerns\CollectsUserErrors;
use App\Jobs\SemesterTimetable\Concerns\GathersGenerationData;
use App\Models\SchoolSemester;
use App\Services\SemesterTimetable\Support\TeacherPreferredPeriods;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Setup problems found while gathering generation data are collected (not
 * thrown) for both generation modes, so the errors drawer can list them.
 */
class GenerationSetupErrorsTest extends TestCase
{
    use RefreshDatabase;

    private function gatherer(): object
    {
        return new class {
            use CollectsUserErrors, GathersGenerationData;

            public object $currentSchool;
            public array $payload = ['school_semester_id' => 'ss', 'version_id' => 'v1'];
            public ?string $versionId = 'v1';
            public array $stored = [];

            public function __construct()
            {
                $this->currentSchool = (object) ['id' => 'b'];
            }

            protected function errorsAlreadyStored(string $versionId): bool
            {
                return !empty($this->stored);
            }

            protected function storeUserErrors(string $versionId, string $schoolSemesterId, array $errors): void
            {
                $this->stored[] = compact('versionId', 'schoolSemesterId', 'errors');
            }

            public function __call($name, $arguments)
            {
                return $this->$name(...$arguments);
            }
        };
    }

    private function specialty(): object
    {
        return (object) ['id' => 'swe', 'specialty_name' => 'Software Engineering', 'level' => (object) ['name' => 'Level 200']];
    }

    private function titles(object $gatherer): array
    {
        return $gatherer->userErrors()->pluck('title')->all();
    }

    private function hall(string $id, string $status = 'available', bool $typed = true): void
    {
        DB::table('halls')->insert(['id' => $id, 'name' => "Hall {$id}", 'capacity' => 50, 'status' => $status, 'school_branch_id' => 'b']);
        if ($typed) {
            DB::table('hall_types')->insertOrIgnore(['id' => 'ht', 'name' => 'Lecture', 'key' => 'lecture.hall']);
            DB::table('school_hall_types')->insert(['id' => "sht-{$id}", 'hall_id' => $id, 'hall_type_id' => 'ht', 'school_branch_id' => 'b']);
        }
    }

    private function assignHall(string $id): void
    {
        DB::table('specialty_halls')->insert(['id' => "sh-{$id}", 'specialty_id' => 'swe', 'level_id' => 'l2', 'hall_id' => $id, 'school_branch_id' => 'b']);
    }

    public function test_no_halls_created(): void
    {
        $gatherer = $this->gatherer();

        $this->assertTrue($gatherer->getHalls('b', $this->specialty())->isEmpty());
        $this->assertSame(['No Halls Created'], $this->titles($gatherer));
        $this->assertSame('/hall', $gatherer->userErrors()->first()['additional_params']['path']);
    }

    public function test_halls_exist_but_none_assigned_to_the_specialty(): void
    {
        $this->hall('h1');
        $gatherer = $this->gatherer();

        $gatherer->getHalls('b', $this->specialty());

        $this->assertSame(['No Halls Assigned to Specialty'], $this->titles($gatherer));
        $this->assertStringContainsString('Software Engineering Level 200', $gatherer->userErrors()->first()['description']);
    }

    public function test_assigned_halls_that_are_unavailable_or_untyped(): void
    {
        $this->hall('h1', 'unavailable');
        $this->assignHall('h1');
        $gatherer = $this->gatherer();
        $gatherer->getHalls('b', $this->specialty());
        $this->assertSame(['No Available Halls'], $this->titles($gatherer));

        $this->hall('h2', 'available', typed: false);
        $this->assignHall('h2');
        $gatherer = $this->gatherer();
        $gatherer->getHalls('b', $this->specialty());
        $this->assertSame(['Halls Have No Type'], $this->titles($gatherer));
    }

    public function test_usable_halls_are_returned_as_halls(): void
    {
        $this->hall('h1');
        $this->assignHall('h1');
        $gatherer = $this->gatherer();

        $this->assertSame(['h1'], $gatherer->getHalls('b', $this->specialty())->pluck('id')->all());
        $this->assertFalse($gatherer->hasUserErrors());
    }

    public function test_no_teachers_assigned_and_no_active_teachers(): void
    {
        $gatherer = $this->gatherer();
        $gatherer->getTeachers('b', $this->specialty());
        $this->assertSame(['No Teachers Assigned'], $this->titles($gatherer));

        DB::table('teachers')->insert(['id' => 't1', 'name' => 'Ada L', 'first_name' => 'Ada', 'last_name' => 'L', 'password' => 'x', 'email' => 'ada@example.test', 'username' => 'ada', 'gender_id' => 'g', 'status' => 'inactive', 'school_branch_id' => 'b']);
        DB::table('teacher_specialty_preferences')->insert(['id' => 'tsp', 'teacher_id' => 't1', 'specialty_id' => 'swe', 'school_branch_id' => 'b']);
        $gatherer = $this->gatherer();
        $gatherer->getTeachers('b', $this->specialty());
        $this->assertSame(['No Active Teachers Available'], $this->titles($gatherer));
    }

    public function test_a_failure_that_was_not_collected_is_stored_for_the_drawer(): void
    {
        $gatherer = $this->gatherer();
        $gatherer->recordFailureForDrawer(new AppException('x', 404, 'No Courses Found', 'No active courses were found.'));

        $this->assertSame('No Courses Found', $gatherer->stored[0]['errors'][0]['title']);
        $this->assertSame('No active courses were found.', $gatherer->stored[0]['errors'][0]['description']);

        // An unexpected crash is stored with a safe message, never the internal one.
        $gatherer = $this->gatherer();
        $gatherer->recordFailureForDrawer(new RuntimeException('SQLSTATE[42S02] secret details'));
        $this->assertSame('Timetable Generation Failed', $gatherer->stored[0]['errors'][0]['title']);
        $this->assertStringNotContainsString('SQLSTATE', $gatherer->stored[0]['errors'][0]['description']);
    }

    public function test_a_later_failure_does_not_replace_the_stored_problems(): void
    {
        // The run stored its list of problems; failed() then runs on a fresh copy of the job.
        $gatherer = $this->gatherer();
        $gatherer->stored[] = ['versionId' => 'v1', 'schoolSemesterId' => 'ss', 'errors' => [['title' => 'Algorithms Has No Teacher']]];

        $gatherer->recordFailureForDrawer(new AppException('Validation Process Failed', 422, 'Validation Error', 'Please fix the following issues'));

        $this->assertCount(1, $gatherer->stored);
        $this->assertSame('Algorithms Has No Teacher', $gatherer->stored[0]['errors'][0]['title']);
    }

    private function teacher(string $id, string $status = 'active', bool $inSpecialty = true): void
    {
        DB::table('teachers')->insert(['id' => $id, 'name' => "Teacher {$id}", 'first_name' => 'T', 'last_name' => $id, 'password' => 'x', 'email' => "{$id}@example.test", 'username' => $id, 'gender_id' => 'g', 'status' => $status, 'school_branch_id' => 'b']);
        if ($inSpecialty) {
            DB::table('teacher_specialty_preferences')->insert(['id' => "tsp-{$id}", 'teacher_id' => $id, 'specialty_id' => 'swe', 'school_branch_id' => 'b']);
        }
    }

    private function course(string $id, string $title, ?string $teacherId = null): void
    {
        DB::table('courses')->insert(['id' => $id, 'course_code' => strtoupper($id), 'course_title' => $title, 'credit' => 3, 'status' => 'active', 'semester_id' => 'sem1', 'school_branch_id' => 'b']);
        DB::table('course_specialties')->insert(['id' => "cs-{$id}", 'course_id' => $id, 'specialty_id' => 'swe', 'school_branch_id' => 'b']);
        if ($teacherId) {
            DB::table('teacher_course_preferences')->insert(['id' => "tc-{$id}", 'teacher_id' => $teacherId, 'course_id' => $id, 'school_branch_id' => 'b']);
        }
    }

    private function schoolSemester(): SchoolSemester
    {
        $semester = new SchoolSemester(['semester_id' => 'sem1']);
        $semester->id = 'ss';
        $semester->setRelation('semester', (object) ['name' => 'First Semester']);
        $semester->setRelation('schoolYear', (object) ['specialty' => $this->specialty()]);

        return $semester;
    }

    public function test_each_course_no_active_teacher_can_teach_is_listed_with_where_to_fix_it(): void
    {
        $this->teacher('t1');
        $this->teacher('t2', status: 'inactive');
        $this->teacher('t3', inSpecialty: false);
        $this->course('c1', 'Algorithms', 't1');
        $this->course('c2', 'Databases');
        $this->course('c3', 'Networks', 't2');
        $this->course('c4', 'Compilers', 't3');
        $gatherer = $this->gatherer();

        $teacherCourses = $gatherer->getTeacherCourses('b', ['t1'], $this->schoolSemester());

        $this->assertSame(['c1'], $teacherCourses->pluck('course_id')->all());
        $errors = $gatherer->userErrors()->keyBy(fn($error) => $error['additional_params']['course_id']);
        $this->assertSame(['c2', 'c3', 'c4'], $errors->keys()->sort()->values()->all());

        $this->assertSame('Databases Has No Teacher', $errors['c2']['title']);
        $this->assertSame('/teacher-course', $errors['c2']['additional_params']['path']);
        $this->assertStringContainsString('Databases (C2)', $errors['c2']['description']);

        $this->assertSame('Networks Has No Active Teacher', $errors['c3']['title']);
        $this->assertSame('/teacher', $errors['c3']['additional_params']['path']);
        $this->assertStringContainsString('Teacher t2', $errors['c3']['description']);

        $this->assertSame('Compilers Has No Teacher In This Specialty', $errors['c4']['title']);
        $this->assertSame('/teacher-specialty', $errors['c4']['additional_params']['path']);
    }

    public function test_courses_are_not_listed_when_the_specialty_has_no_usable_teacher(): void
    {
        $this->course('c1', 'Algorithms');
        $gatherer = $this->gatherer();

        $gatherer->getTeacherCourses('b', [], $this->schoolSemester());

        $this->assertFalse($gatherer->hasUserErrors());
    }

    public function test_preferred_periods_are_read_through_the_teacher_availability(): void
    {
        $this->teacher('t1');
        $this->teacher('t2');
        DB::table('teacher_availabilities')->insert([
            ['id' => 'a1', 'teacher_id' => 't1', 'school_semester_id' => 'ss', 'school_branch_id' => 'b'],
            ['id' => 'a2', 'teacher_id' => 't2', 'school_semester_id' => 'other', 'school_branch_id' => 'b'],
        ]);
        DB::table('teacher_availability_slots')->insert([
            ['id' => 's1', 'availability_id' => 'a1', 'day_of_week' => 'Monday', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'school_branch_id' => 'b'],
            ['id' => 's2', 'availability_id' => 'a2', 'day_of_week' => 'monday', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'school_branch_id' => 'b'],
        ]);

        $periods = app(TeacherPreferredPeriods::class)->forGeneration('b', 'ss', ['t1', 't2']);

        $this->assertSame([[
            'teacher_id' => 't1', 'teacher_name' => 'Teacher t1', 'day' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00',
        ]], $periods);
    }

    public function test_requested_assignments_the_class_cannot_take_are_listed(): void
    {
        $this->teacher('t1');
        $this->teacher('t2');
        $this->course('c1', 'Algorithms', 't1');
        $this->hall('h1');
        $this->hall('h9');
        $this->assignHall('h1');
        $gatherer = $this->gatherer();
        $teacherCourses = $gatherer->getTeacherCourses('b', ['t1', 't2'], $this->schoolSemester());
        $halls = $gatherer->getHalls('b', $this->specialty());
        $at = ['day' => 'monday', 'start_time' => '08:00', 'end_time' => '09:00'];

        $gatherer->checkRequestedAssignments([
            ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1', ...$at],
            ['course_id' => 'c1', 'teacher_id' => 't2', 'hall_id' => 'h1', ...$at],
            ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h9', ...$at],
        ], $teacherCourses, $halls);

        $errors = $gatherer->userErrors();
        $this->assertCount(2, $errors);
        $this->assertSame('Requested Assignment For Algorithms Can\'t Be Placed', $errors[0]['title']);
        $this->assertStringContainsString("Teacher t2 can't teach Algorithms", $errors[0]['description']);
        $this->assertStringContainsString("Hall h9 can't be used by this class", $errors[1]['description']);
    }
}
