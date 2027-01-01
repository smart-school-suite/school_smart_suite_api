<?php

namespace Tests\Feature\Teacher;

use App\Models\SchoolBranchSetting;
use App\Models\Teacher;
use App\Services\SemesterTimetable\Support\TeacherPreferredPeriods;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ActivatesTeachers;
use Tests\TestCase;

/**
 * A teacher choosing when they prefer to teach, from the teacher app.
 *
 * tea-1 works in two schools. In b1 they teach Software Engineering: the
 * first semester runs with its timetable out, the second is still open. In b2
 * they teach Nursing, whose first semester is open.
 */
class TeacherPreferredTimesTest extends TestCase
{
    use ActivatesTeachers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-09 09:00:00');

        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'Bright Future', 'type' => 'university', 'country_id' => 'cm']);
        DB::table('levels')->insert(['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't']);
        DB::table('genders')->insert(['id' => 'female', 'name' => 'Female']);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('semesters')->insert([
            ['id' => 'first', 'name' => 'first semester', 'count' => 1, 'program_name' => 's1'],
            ['id' => 'second', 'name' => 'second semester', 'count' => 2, 'program_name' => 's2'],
        ]);
        foreach (['tea-1', 'tea-2'] as $id) {
            DB::table('teachers')->insert(['id' => $id, 'name' => $id, 'first_name' => $id, 'last_name' => 'L', 'password' => 'x', 'username' => $id, 'email' => "$id@example.test", 'gender_id' => 'female']);
        }
        foreach (['b1' => ['swe', 'Software Engineering'], 'b2' => ['nur', 'Nursing']] as $branch => [$specialty, $name]) {
            DB::table('school_branches')->insert(['id' => $branch, 'school_id' => 'school-1', 'name' => "Branch $branch", 'abbreviation' => strtoupper($branch)]);
            DB::table('departments')->insert(['id' => "d-$branch", 'department_name' => 'D', 'school_branch_id' => $branch]);
            DB::table('specialties')->insert(['id' => $specialty, 'specialty_name' => $name, 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => $branch, 'department_id' => "d-$branch", 'level_id' => 'lvl-1']);
            DB::table('school_academic_years')->insert(['id' => "sy-$specialty", 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => $specialty, 'system_academic_year_id' => 'sys-26', 'school_branch_id' => $branch]);
            DB::table('teacher_school_branches')->insert(['id' => "m-$branch", 'teacher_id' => 'tea-1', 'school_branch_id' => $branch, 'status' => 'active', 'joined_at' => $branch === 'b1' ? '2026-01-01' : '2026-02-01']);
            DB::table('teacher_specialty_preferences')->insert(['id' => "tsp-$branch", 'teacher_id' => 'tea-1', 'specialty_id' => $specialty, 'school_branch_id' => $branch]);
        }
        DB::table('teacher_school_branches')->insert(['id' => 'm-tea-2', 'teacher_id' => 'tea-2', 'school_branch_id' => 'b1', 'status' => 'active', 'joined_at' => '2026-01-01']);
        $this->semester('swe-1', 'b1', 'swe', 'first', '2026-10-05', '2027-01-29', true);
        $this->semester('swe-2', 'b1', 'swe', 'second', '2027-02-15', '2027-06-11', false);
        $this->semester('nur-1', 'b2', 'nur', 'first', '2026-11-16', '2027-02-26', false);
        $this->activateTeachers();
    }

    private function semester(string $id, string $branch, string $specialty, string $semester, string $start, string $end, bool $published): void
    {
        DB::table('school_semesters')->insert(['id' => $id, 'semester_id' => $semester, 'school_year_id' => "sy-$specialty", 'school_branch_id' => $branch, 'start_date' => $start, 'end_date' => $end, 'timetable_published' => $published]);
    }

    private function setting(string $branch, string $key, mixed $value): void
    {
        DB::table('setting_categories')->insertOrIgnore(['id' => 'cat', 'name' => 'Timetable', 'key' => 'cat']);
        DB::table('setting_definations')->insertOrIgnore(['id' => "def-$key", 'name' => $key, 'key' => $key, 'data_type' => 'string', 'default_value' => json_encode($value), 'setting_category_id' => 'cat']);
        SchoolBranchSetting::create(['school_branch_id' => $branch, 'setting_defination_id' => "def-$key", 'value' => $value]);
    }

    private function send(string $method, string $semester, array $data = [], string $teacher = 'tea-1'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->withToken(Teacher::find($teacher)->createToken('test')->plainTextToken);

        return $this->json($method, "/api/v1/school-semester/teacher/semesters/$semester/preferred-times", $data);
    }

    private function save(string $semester, array $times, string $teacher = 'tea-1'): TestResponse
    {
        return $this->send('PUT', $semester, ['times' => array_map(fn ($t) => ['day' => $t[0], 'start_time' => $t[1], 'end_time' => $t[2]], $times)], $teacher);
    }

    private function statuses(): array
    {
        $this->app['auth']->forgetGuards();
        $this->withToken(Teacher::find('tea-1')->createToken('test')->plainTextToken);

        return collect($this->getJson('/api/v1/school-semester/teacher/semesters')->assertOk()->json('data'))
            ->mapWithKeys(fn ($row) => [$row['id'] => $row['preferred_times']['status']])->all();
    }

    public function test_the_semesters_of_every_school_say_whether_times_can_be_chosen(): void
    {
        $this->assertSame(['swe-1' => 'published', 'swe-2' => 'open', 'nur-1' => 'open'], $this->statuses());

        $this->setting('b2', 'timetable.ignore_teacher_preference', true);
        DB::table('school_semesters')->where('id', 'swe-1')->update(['end_date' => '2026-11-01']);
        $this->assertSame(['swe-1' => 'ended', 'swe-2' => 'open', 'nur-1' => 'not_used'], $this->statuses());

        // A school the teacher is not active in is left out.
        DB::table('teacher_school_branches')->where('id', 'm-b2')->update(['status' => 'inactive']);
        $this->assertSame(['swe-1', 'swe-2'], array_keys($this->statuses()));
        $this->send('GET', 'nur-1')->assertNotFound();
    }

    public function test_the_periods_to_choose_from_are_the_schools_own(): void
    {
        $periods = $this->send('GET', 'swe-2')->assertOk()->json('data.periods');
        $this->assertCount(9, $periods);
        $this->assertSame([['start_time' => '08:00', 'end_time' => '09:00'], ['start_time' => '16:00', 'end_time' => '17:00']], [$periods[0], $periods[8]]);

        $this->setting('b1', 'timetable.school_day_start', '07:30');
        $this->setting('b1', 'timetable.school_day_end', '16:00');
        $this->setting('b1', 'timetable.period_duration', 120);
        // The last half hour can't hold a lesson.
        $this->assertSame(['07:30', '09:30', '11:30', '13:30'], array_column($this->send('GET', 'swe-2')->json('data.periods'), 'start_time'));
        // The other school keeps its own.
        $this->assertCount(9, $this->send('GET', 'nur-1')->json('data.periods'));
    }

    public function test_saving_replaces_the_times_and_joins_periods_that_follow_each_other(): void
    {
        $this->save('swe-2', [['friday', '08:00', '09:00']])->assertOk();
        $expected = [
            ['day' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00'],
            ['day' => 'monday', 'start_time' => '11:00', 'end_time' => '12:00'],
            ['day' => 'wednesday', 'start_time' => '14:00', 'end_time' => '15:00'],
        ];
        $this->save('swe-2', [['wednesday', '14:00', '15:00'], ['monday', '09:00', '10:00'], ['monday', '08:00', '09:00'], ['monday', '11:00', '12:00']])
            ->assertOk()->assertJsonPath('data', ['status' => 'open', 'times' => $expected]);

        $this->assertSame($expected, $this->send('GET', 'swe-2')->json('data.semester.preferred_times.times'));
        $this->assertSame(1, DB::table('teacher_availabilities')->count());

        // What the timetable generator reads: two hours in a row can hold a two hour lesson.
        $read = app(TeacherPreferredPeriods::class)->forGeneration('b1', 'swe-2', ['tea-1']);
        $this->assertEqualsCanonicalizing(
            [['monday', '08:00', '10:00'], ['monday', '11:00', '12:00'], ['wednesday', '14:00', '15:00']],
            array_map(fn ($p) => [$p['day'], $p['start_time'], $p['end_time']], $read),
        );

        $this->save('swe-2', [])->assertOk();
        $this->assertSame(0, DB::table('teacher_availability_slots')->count());
    }

    public function test_times_can_be_chosen_for_another_school_than_the_one_in_use(): void
    {
        $this->save('nur-1', [['monday', '08:00', '09:00']])->assertOk();

        $this->assertSame(['b2', 'b2'], [DB::table('teacher_availabilities')->value('school_branch_id'), DB::table('teacher_availability_slots')->value('school_branch_id')]);
    }

    public function test_closed_semesters_other_peoples_semesters_and_odd_times_are_refused(): void
    {
        $this->save('swe-1', [['monday', '08:00', '09:00']])->assertStatus(409);
        $this->save('swe-2', [['monday', '08:00', '09:00']], 'tea-2')->assertNotFound();
        $this->save('swe-2', [['monday', '08:15', '09:00']])->assertStatus(422);
        $this->save('swe-2', [['monday', '17:00', '18:00']])->assertStatus(422);
        $this->save('swe-2', [['monday', '10:00', '09:00']])->assertStatus(422);
        $this->save('swe-2', [['someday', '08:00', '09:00']])->assertStatus(422);
        $this->setting('b1', 'timetable.ignore_teacher_preference', true);
        $this->save('swe-2', [['monday', '08:00', '09:00']])->assertStatus(409);

        $this->assertSame(0, DB::table('teacher_availability_slots')->count());
    }

    public function test_times_of_other_semesters_can_be_copied_whatever_the_school(): void
    {
        $this->save('swe-2', [['monday', '08:00', '09:00']])->assertOk();

        $data = $this->send('GET', 'nur-1')->json('data');
        $this->assertSame([], $data['semester']['preferred_times']['times']);
        $this->assertCount(1, $data['copy_from']);
        $this->assertSame(
            ['swe-2', 'second semester', 'Software Engineering', 'B1', [['day' => 'monday', 'start_time' => '08:00', 'end_time' => '09:00']]],
            [$data['copy_from'][0]['id'], $data['copy_from'][0]['semester_name'], $data['copy_from'][0]['specialty_name'], $data['copy_from'][0]['school_branch']['abbreviation'], $data['copy_from'][0]['times']],
        );
        // Not from itself.
        $this->assertSame([], $this->send('GET', 'swe-2')->json('data.copy_from'));
    }

    public function test_lessons_in_any_school_are_busy_times_while_the_semester_runs(): void
    {
        DB::table('courses')->insert(['id' => 'data', 'course_code' => 'SWE101', 'course_title' => 'Data', 'credit' => 4, 'semester_id' => 'first', 'school_branch_id' => 'b1', 'status' => 'active']);
        DB::table('timetable_versions')->insert(['id' => 'v', 'version_number' => 1, 'label' => 'V1', 'scheduler_status' => 'optimal', 'school_branch_id' => 'b1', 'school_semester_id' => 'swe-1']);
        DB::table('timetable_slots')->insert(['id' => 'l', 'version_id' => 'v', 'school_branch_id' => 'b1', 'day_of_week' => 'tuesday', 'start_time' => '08:00', 'end_time' => '10:00', 'break' => false, 'course_id' => 'data', 'teacher_id' => 'tea-1']);

        // The nursing semester overlaps the running one; the next semester does not.
        $this->assertSame([['day' => 'tuesday', 'start_time' => '08:00', 'end_time' => '10:00']], $this->send('GET', 'nur-1')->json('data.busy'));
        $this->assertSame([], $this->send('GET', 'swe-2')->json('data.busy'));
    }
}
