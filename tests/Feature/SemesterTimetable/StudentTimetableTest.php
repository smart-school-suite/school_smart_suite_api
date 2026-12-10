<?php

namespace Tests\Feature\SemesterTimetable;

use App\Exceptions\AppException;
use App\Services\SemesterTimetable\StudentTimetable;
use App\Services\SemesterTimetable\TimetableRequestPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentTimetableTest extends TestCase
{
    use RefreshDatabase;

    /** What the fake MongoDB lookup returns as the version's request payload. */
    private ?array $requestPayload = null;

    protected function setUp(): void
    {
        parent::setUp();

        $test = $this;
        $this->app->instance(TimetableRequestPayload::class, new class($test) extends TimetableRequestPayload {
            public function __construct(private $test) {}

            public function forVersion(string $schoolBranchId, string $versionId): ?array
            {
                return $this->test->payloadFor($versionId);
            }
        });

        DB::table('school_branches')->insert(['id' => 'branch-1', 'name' => 'Main', 'abbreviation' => 'M', 'school_id' => 'school-1']);
        DB::table('semesters')->insert([
            ['id' => 'sem-1', 'name' => 'first semester', 'count' => 1, 'program_name' => 'FIS'],
            ['id' => 'sem-2', 'name' => 'second semester', 'count' => 2, 'program_name' => 'SES'],
        ]);
        DB::table('level_types')->insert(['id' => 'type-100', 'name' => '100-Level Start', 'program_name' => 'level_start_100', 'description' => '-']);
        DB::table('levels')->insert(['id' => 'lvl-2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'lvl-2', 'level_type_id' => 'type-100']);
        DB::table('departments')->insert(['id' => 'computing', 'department_name' => 'Computing', 'school_branch_id' => 'branch-1']);
        DB::table('specialties')->insert(['id' => 'swe', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'computing', 'level_id' => 'lvl-2']);
        DB::table('school_academic_years')->insert(['id' => 'sy-1', 'system_academic_year_id' => 'sys-1', 'specialty_id' => 'swe', 'school_branch_id' => 'branch-1', 'start_date' => now()->subMonths(4)->toDateString(), 'end_date' => now()->addMonths(8)->toDateString()]);
        DB::table('courses')->insert(['id' => 'c-1', 'course_code' => 'SWE201', 'course_title' => 'Data Structures', 'credit' => 4, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active']);

        DB::table('students')->insert([
            'id' => 'stu-1', 'name' => 'Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'stu-1@example.com', 'password' => 'secret', 'username' => 'stu-1',
            'school_branch_id' => 'branch-1', 'specialty_id' => 'swe', 'school_academic_year_id' => 'sy-1',
            'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's',
        ]);
    }

    private function semester(string $id, string $semesterId, int $startOffset, int $endOffset, bool $published = true): void
    {
        DB::table('school_semesters')->insert([
            'id' => $id, 'semester_id' => $semesterId, 'school_year_id' => 'sy-1', 'school_branch_id' => 'branch-1',
            'start_date' => now()->addDays($startOffset)->toDateString(), 'end_date' => now()->addDays($endOffset)->toDateString(),
            'timetable_published' => $published,
        ]);
    }

    private function version(string $id, string $schoolSemesterId): void
    {
        DB::table('timetable_versions')->insert([
            'id' => $id, 'version_number' => 1, 'label' => 'Version 1', 'scheduler_status' => 'optimal',
            'school_branch_id' => 'branch-1', 'school_semester_id' => $schoolSemesterId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('timetable_slots')->insert([
            ['id' => "$id-s1", 'version_id' => $id, 'school_branch_id' => 'branch-1', 'day_of_week' => 'monday', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'break' => false, 'course_id' => 'c-1'],
            ['id' => "$id-s2", 'version_id' => $id, 'school_branch_id' => 'branch-1', 'day_of_week' => 'monday', 'start_time' => '12:00:00', 'end_time' => '13:00:00', 'break' => true, 'course_id' => null],
        ]);
    }

    private function current(string $studentId = 'stu-1'): array
    {
        return app(StudentTimetable::class)->current((object) ['id' => 'branch-1'], $studentId);
    }

    public function test_the_running_semester_comes_with_its_active_timetable(): void
    {
        $this->semester('ss-1', 'sem-1', -10, 50);
        $this->semester('ss-2', 'sem-2', 60, 150);
        $this->version('v-1', 'ss-1');

        $result = $this->current();

        $this->assertSame('current', $result['status']);
        $this->assertSame('ss-1', $result['school_semester']->id);
        $semester = $result['school_semester']->toArray();
        $this->assertSame('first semester', $semester['semester']['name']);
        $this->assertSame('Software Engineering', $semester['school_year']['specialty']['specialty_name']);
        $this->assertSame('Level 200', $semester['school_year']['specialty']['level']['name']);

        $this->assertSame('v-1', $result['timetable']['version']['id']);
        $monday = collect($result['timetable']['timetable'])->firstWhere('day', 'monday');
        $this->assertSame(['08:00', '12:00'], collect($monday['slots'])->pluck('start_time')->all());
        $this->assertSame('SWE201', $monday['slots'][0]['course_code']);
        $this->assertTrue($monday['slots'][1]['break']);
    }

    public function test_between_semesters_the_next_one_is_shown(): void
    {
        $this->semester('ss-1', 'sem-1', -100, -20);
        $this->semester('ss-2', 'sem-2', 10, 90);

        $result = $this->current();

        $this->assertSame('upcoming', $result['status']);
        $this->assertSame('ss-2', $result['school_semester']->id);
        $this->assertNull($result['timetable']);
    }

    public function test_after_the_last_semester_the_latest_one_is_shown(): void
    {
        $this->semester('ss-1', 'sem-1', -200, -120);
        $this->semester('ss-2', 'sem-2', -100, -20);

        $result = $this->current();

        $this->assertSame('past', $result['status']);
        $this->assertSame('ss-2', $result['school_semester']->id);
    }

    public function test_an_unpublished_timetable_is_not_shown(): void
    {
        $this->semester('ss-1', 'sem-1', -10, 50, published: false);
        $this->version('v-1', 'ss-1');

        $result = $this->current();

        $this->assertSame('ss-1', $result['school_semester']->id);
        $this->assertNull($result['timetable']);
    }

    public function test_a_student_without_semesters_gets_nothing(): void
    {
        $this->assertSame(['status' => null, 'school_semester' => null, 'timetable' => null], $this->current());
    }

    public function test_an_unknown_student_is_refused(): void
    {
        $this->expectException(AppException::class);
        $this->current('nobody');
    }

    public function test_the_endpoint_is_routed(): void
    {
        $this->semester('ss-1', 'sem-1', -10, 50);
        $this->version('v-1', 'ss-1');

        $this->assertSame(
            'semesterTimetable.student.current',
            app('router')->getRoutes()->match(app('request')->create('/api/v1/semester-timetable/student/stu-1/current'))->getName()
        );
    }

    public function test_lessons_say_whether_their_course_is_joint(): void
    {
        DB::table('specialties')->insert(['id' => 'cs', 'specialty_name' => 'Computer Science', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'computing', 'level_id' => 'lvl-2']);
        DB::table('courses')->insert(['id' => 'c-2', 'course_code' => 'SWE205', 'course_title' => 'Networks', 'credit' => 3, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active']);
        DB::table('course_specialties')->insert([
            ['id' => 'cs-1', 'course_id' => 'c-1', 'specialty_id' => 'swe', 'school_branch_id' => 'branch-1'],
            ['id' => 'cs-2', 'course_id' => 'c-1', 'specialty_id' => 'cs', 'school_branch_id' => 'branch-1'],
            ['id' => 'cs-3', 'course_id' => 'c-2', 'specialty_id' => 'swe', 'school_branch_id' => 'branch-1'],
        ]);
        $this->semester('ss-1', 'sem-1', -10, 50);
        $this->version('v-1', 'ss-1');
        DB::table('timetable_slots')->insert(['id' => 'v-1-s3', 'version_id' => 'v-1', 'school_branch_id' => 'branch-1', 'day_of_week' => 'tuesday', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'break' => false, 'course_id' => 'c-2']);

        $slots = collect($this->current()['timetable']['timetable'])->flatMap(fn($day) => $day['slots'])->keyBy('id');

        $this->assertTrue($slots['v-1-s1']['is_joint']);
        $this->assertSame([['id' => 'cs', 'specialty_name' => 'Computer Science', 'level_name' => 'Level 200', 'level_number' => 200]], $slots['v-1-s1']['shared_specialties']);
        $this->assertFalse($slots['v-1-s3']['is_joint']);
        $this->assertSame([], $slots['v-1-s3']['shared_specialties']);
        $this->assertFalse($slots['v-1-s2']['is_joint']);
    }

    public function payloadFor(string $versionId): ?array
    {
        return $this->requestPayload;
    }

    public function test_the_school_day_comes_from_the_generation_request(): void
    {
        $this->requestPayload = ['operational_period' => [
            'start_time' => '07:00',
            'end_time' => '17:00',
            'operational_days' => ['friday', 'monday', 'Wednesday', 'monday'],
            'day_exceptions' => [['day' => 'friday', 'start_time' => '07:00', 'end_time' => '13:00']],
        ]];
        $this->semester('ss-1', 'sem-1', -10, 50);
        $this->version('v-1', 'ss-1');

        $this->assertSame([
            ['day' => 'monday', 'start_time' => '07:00', 'end_time' => '17:00'],
            ['day' => 'wednesday', 'start_time' => '07:00', 'end_time' => '17:00'],
            ['day' => 'friday', 'start_time' => '07:00', 'end_time' => '13:00'],
        ], $this->current()['timetable']['school_days']);
    }

    public function test_without_a_usable_request_the_school_day_is_unknown(): void
    {
        $this->semester('ss-1', 'sem-1', -10, 50);
        $this->version('v-1', 'ss-1');

        $result = $this->current();
        $this->assertNull($result['timetable']['school_days']);
        $this->assertNotEmpty($result['timetable']['timetable']);

        $this->assertNull(StudentTimetable::schoolDays(['start_time' => '7am', 'end_time' => '17:00', 'operational_days' => ['monday']]));
        $this->assertNull(StudentTimetable::schoolDays(['start_time' => '07:00', 'end_time' => '17:00', 'operational_days' => []]));
    }
}
