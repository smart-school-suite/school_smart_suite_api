<?php

namespace Tests\Feature\Teacher;

use App\Models\Student;
use App\Models\Teacher;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What the teacher app shows the signed-in teacher: timetable, semesters,
 * courses, exams, announcements and events, each with its school branch.
 *
 * tea-1 teaches Data Structures to Software Engineering and Networks jointly
 * to Software Engineering and Computer Science. Accounting is not theirs.
 */
class TeacherAppTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use \Tests\Concerns\ActivatesTeachers;
    use RefreshDatabase;

    private const BRANCH = ['id' => 'branch-1', 'name' => 'Experiential Institute', 'abbreviation' => 'EXHIST', 'school_name' => 'Bright Future'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-09 09:00:00');

        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'Bright Future', 'type' => 'university', 'country_id' => 'cm']);
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Experiential Institute', 'abbreviation' => 'EXHIST']);
        DB::table('levels')->insert(['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't']);
        DB::table('departments')->insert(['id' => 'computing', 'department_name' => 'Computing', 'school_branch_id' => 'branch-1']);
        DB::table('genders')->insert(['id' => 'female', 'name' => 'Female']);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('semesters')->insert([
            ['id' => 'first', 'name' => 'first semester', 'count' => 1, 'program_name' => 's1'],
            ['id' => 'second', 'name' => 'second semester', 'count' => 2, 'program_name' => 's2'],
        ]);
        DB::table('exam_types')->insert(['id' => 'ca-1', 'exam_name' => 'First Semester CA', 'semester' => 'first', 'type' => 'ca', 'program_name' => 'c1', 'semester_id' => 'first']);
        DB::table('halls')->insert([
            ['id' => 'hall-1', 'name' => 'Hall One', 'capacity' => 100, 'school_branch_id' => 'branch-1'],
            ['id' => 'hall-2', 'name' => 'Hall Two', 'capacity' => 100, 'school_branch_id' => 'branch-1'],
        ]);

        foreach (['swe' => 'Software Engineering', 'cs' => 'Computer Science', 'acc' => 'Accounting'] as $id => $name) {
            DB::table('specialties')->insert(['id' => $id, 'specialty_name' => $name, 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'computing', 'level_id' => 'lvl-1']);
            DB::table('school_academic_years')->insert(['id' => "sy-$id", 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => $id, 'system_academic_year_id' => 'sys-26', 'school_branch_id' => 'branch-1']);
            DB::table('exams')->insert(['id' => "exam-$id", 'school_branch_id' => 'branch-1', 'exam_type_id' => 'ca-1', 'school_year_id' => "sy-$id", 'max_score' => 30, 'start_date' => '2026-11-23', 'end_date' => '2026-11-27']);
        }
        // Computer Science starts and ends a week later.
        $this->semester('ss-swe', 'swe', 'first', '2026-10-05', '2027-01-29');
        $this->semester('ss-cs', 'cs', 'first', '2026-10-12', '2027-02-05');
        $this->semester('ss-acc', 'acc', 'first', '2026-10-05', '2027-01-29');
        $this->semester('ss-swe-2', 'swe', 'second', '2027-02-15', '2027-06-11', published: false);

        $this->course('data', 'SWE101', 'Data Structures', 4, ['swe']);
        $this->course('net', 'SWE103', 'Networks', 3, ['swe', 'cs']);
        $this->course('ledger', 'ACC101', 'Ledgers', 3, ['acc']);

        foreach (['tea-1' => 'Ada', 'tea-2' => 'Fon'] as $id => $name) {
            DB::table('teachers')->insert(['id' => $id, 'name' => $name, 'first_name' => $name, 'last_name' => 'L', 'password' => 'x', 'username' => $id, 'email' => "$id@example.test", 'gender_id' => 'female']);
            DB::table('teacher_school_branches')->insert(['id' => "m-$id", 'teacher_id' => $id, 'school_branch_id' => 'branch-1', 'status' => 'active', 'joined_at' => '2026-01-01']);
        }
        DB::table('teacher_course_preferences')->insert(['id' => 'tcp-1', 'teacher_id' => 'tea-1', 'course_id' => 'data', 'school_branch_id' => 'branch-1']);

        $this->lesson('l-data', 'ss-swe', 'data', 'tea-1', 'tuesday', '08:00:00', '10:00:00', 'hall-1');
        $this->lesson('l-net-swe', 'ss-swe', 'net', 'tea-1', 'monday', '07:30:00', '10:00:00', null);
        $this->lesson('l-net-cs', 'ss-cs', 'net', 'tea-1', 'monday', '07:30:00', '10:00:00', 'hall-2');
        $this->lesson('l-ledger', 'ss-acc', 'ledger', 'tea-2', 'monday', '08:00:00', '10:00:00', 'hall-1');

        $this->activateTeachers();
    }

    private function semester(string $id, string $specialty, string $semester, string $start, string $end, bool $published = true): void
    {
        DB::table('school_semesters')->insert(['id' => $id, 'semester_id' => $semester, 'school_year_id' => "sy-$specialty", 'school_branch_id' => 'branch-1', 'start_date' => $start, 'end_date' => $end, 'timetable_published' => $published]);
    }

    private function course(string $id, string $code, string $title, int $credit, array $specialties): void
    {
        DB::table('courses')->insert(['id' => $id, 'course_code' => $code, 'course_title' => $title, 'credit' => $credit, 'semester_id' => 'first', 'school_branch_id' => 'branch-1', 'status' => 'active']);
        foreach ($specialties as $specialty) {
            DB::table('course_specialties')->insert(['id' => "$id-$specialty", 'course_id' => $id, 'specialty_id' => $specialty, 'school_branch_id' => 'branch-1']);
        }
    }

    private function lesson(string $id, string $semester, string $course, string $teacher, string $day, string $start, string $end, ?string $hall): void
    {
        DB::table('timetable_versions')->insertOrIgnore(['id' => "v-$semester", 'version_number' => 1, 'label' => 'Version 1', 'scheduler_status' => 'optimal', 'school_branch_id' => 'branch-1', 'school_semester_id' => $semester, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('timetable_slots')->insert(['id' => $id, 'version_id' => "v-$semester", 'school_branch_id' => 'branch-1', 'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end, 'break' => false, 'course_id' => $course, 'teacher_id' => $teacher, 'hall_id' => $hall]);
    }

    private function paper(string $exam, string $course, string $date, ?string $invigilator = null): string
    {
        $id = "$exam-$course";
        DB::table('exam_timetable_slots')->insert(['id' => $id, 'date' => $date, 'start_time' => '08:00', 'end_time' => '10:00', 'exam_id' => $exam, 'course_id' => $course, 'version_id' => "v-$exam", 'school_branch_id' => 'branch-1']);
        foreach (['hall-1', 'hall-2'] as $hall) {
            DB::table('exam_session_halls')->insert(['id' => "$id-$hall", 'exam_slot_id' => $id, 'hall_id' => $hall, 'specialty_id' => 'swe', 'candidate_count' => 40, 'school_branch_id' => 'branch-1']);
        }
        if ($invigilator) {
            DB::table('exam_invigilators')->insert(['id' => "inv-$id", 'exam_id' => $exam, 'actorable_id' => $invigilator, 'actorable_type' => Teacher::class, 'school_branch_id' => 'branch-1']);
            DB::table('exam_session_invigs')->insert(['id' => "si-$id", 'exam_slot_id' => $id, 'exam_session_hall_id' => "$id-hall-2", 'invigilator_id' => "inv-$id", 'school_branch_id' => 'branch-1']);
        }

        return $id;
    }

    /** The data of a GET as the teacher (with a real token, as the app sends). */
    private function dataFor(string $path, string $teacher = 'tea-1'): mixed
    {
        $this->app['auth']->forgetGuards();
        $this->withToken(Teacher::find($teacher)->createToken('test')->plainTextToken);

        return $this->getJson("/api/v1/$path")->assertOk()->json('data');
    }

    public function test_the_timetable_has_the_teachers_own_lessons_with_their_classes_and_branch(): void
    {
        $data = $this->dataFor('semester-timetable/teacher/current');

        $this->assertSame('current', $data['status']);
        $this->assertSame('first semester', $data['school_semester']['semester']['name']);
        // From the first class to start to the last to end.
        $this->assertSame(['2026-10-05', '2027-02-05'], [$data['school_semester']['start_date'], $data['school_semester']['end_date']]);
        $this->assertSame(self::BRANCH, $data['school_branch']);

        $days = collect($data['timetable']['timetable'])->keyBy('day');
        $this->assertEqualsCanonicalizing(['monday', 'tuesday'], $days->keys()->all());

        // The joint lesson is on both classes' timetables: one lesson here.
        $this->assertCount(1, $days['monday']['slots']);
        $joint = $days['monday']['slots'][0];
        $this->assertSame(['SWE103', '07:30', '10:00', 'Hall Two', true], [$joint['course_code'], $joint['start_time'], $joint['end_time'], $joint['hall_name'], $joint['is_joint']]);
        $classes = collect($joint['classes'])->keyBy('specialty_id');
        $this->assertSame(['2026-10-05', '2027-01-29'], [$classes['swe']['starts_on'], $classes['swe']['ends_on']]);
        $this->assertSame(['Computer Science', 'Level 100', '2026-10-12'], [$classes['cs']['specialty_name'], $classes['cs']['level_name'], $classes['cs']['starts_on']]);

        $this->assertFalse($days['tuesday']['slots'][0]['is_joint']);
        $this->assertSame(self::BRANCH, $days['tuesday']['slots'][0]['school_branch']);
    }

    public function test_joint_course_slots_are_lessons_too_and_not_counted_twice(): void
    {
        DB::table('semester_joint_courses')->insert(['id' => 'jc', 'school_branch_id' => 'branch-1', 'semester_id' => 'first', 'course_id' => 'net', 'school_year_id' => 'sys-26']);
        foreach (['ss-swe', 'ss-cs'] as $semester) {
            DB::table('semester_joint_course_refs')->insert(['id' => "ref-$semester", 'semester_joint_course_id' => 'jc', 'school_semester_id' => $semester, 'school_branch_id' => 'branch-1']);
        }
        foreach (['monday' => ['07:30', '10:00'], 'friday' => ['13:00', '15:00']] as $day => [$start, $end]) {
            DB::table('joint_course_slots')->insert(['id' => "js-$day", 'semester_joint_course_id' => 'jc', 'school_branch_id' => 'branch-1', 'teacher_id' => 'tea-1', 'hall_id' => 'hall-2', 'day' => $day, 'start_time' => $start, 'end_time' => $end]);
        }

        $days = collect($this->dataFor('semester-timetable/teacher/current')['timetable']['timetable'])->keyBy('day');

        $this->assertCount(1, $days['monday']['slots']);
        $this->assertCount(2, $days['friday']['slots'][0]['classes']);
    }

    public function test_an_unpublished_timetable_is_not_shown(): void
    {
        DB::table('school_semesters')->update(['timetable_published' => false]);

        $data = $this->dataFor('semester-timetable/teacher/current');

        $this->assertNull($data['timetable']);
        $this->assertSame('first semester', $data['school_semester']['semester']['name']);
    }

    public function test_a_teacher_with_nothing_yet_gets_empty_answers(): void
    {
        DB::table('timetable_slots')->where('teacher_id', 'tea-2')->delete();

        $data = $this->dataFor('semester-timetable/teacher/current', 'tea-2');
        $this->assertNull($data['status']);
        $this->assertNull($data['school_semester']);
        $this->assertSame([], $data['papers']);
        foreach (['school-semester/teacher/semesters', 'course/teacher/courses', 'exam/teacher/exams', 'announcement/teacher/announcements', 'school-event/teacher/event-upcoming'] as $path) {
            $this->assertSame([], $this->dataFor($path, 'tea-2'), $path);
        }
    }

    public function test_the_schedule_has_every_school_and_semester_with_what_to_filter_by(): void
    {
        // The same class last year, with a lesson at the same time in another hall.
        DB::table('system_academic_years')->insert(['id' => 'sys-25', 'name' => '2025/2026', 'year_start' => 2025, 'year_end' => 2026]);
        DB::table('school_academic_years')->insert(['id' => 'sy-old', 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'specialty_id' => 'swe', 'system_academic_year_id' => 'sys-25', 'school_branch_id' => 'branch-1']);
        $this->semester('ss-old', 'old', 'first', '2025-10-06', '2026-01-30');
        $this->lesson('l-old', 'ss-old', 'data', 'tea-1', 'tuesday', '08:00:00', '10:00:00', 'hall-2');
        // A second school, and one where their activation has not started.
        foreach (['branch-2' => 'City Campus', 'branch-3' => 'Closed Campus'] as $id => $name) {
            DB::table('school_branches')->insert(['id' => $id, 'school_id' => 'school-1', 'name' => $name, 'abbreviation' => strtoupper($id)]);
            DB::table('teacher_school_branches')->insert(['id' => "m-$id", 'teacher_id' => 'tea-1', 'school_branch_id' => $id, 'status' => 'active', 'joined_at' => '2026-02-01']);
            DB::table('specialties')->insert(['id' => "nur-$id", 'specialty_name' => 'Nursing', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => $id, 'department_id' => 'computing', 'level_id' => 'lvl-1']);
            DB::table('school_academic_years')->insert(['id' => "sy-$id", 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => "nur-$id", 'system_academic_year_id' => 'sys-26', 'school_branch_id' => $id]);
            DB::table('school_semesters')->insert(['id' => "ss-$id", 'semester_id' => 'first', 'school_year_id' => "sy-$id", 'school_branch_id' => $id, 'start_date' => '2026-10-19', 'end_date' => '2027-02-12', 'timetable_published' => true]);
            DB::table('courses')->insert(['id' => "bio-$id", 'course_code' => 'NUR101', 'course_title' => 'Biology', 'credit' => 3, 'semester_id' => 'first', 'school_branch_id' => $id, 'status' => 'active']);
            DB::table('timetable_versions')->insert(['id' => "v-$id", 'version_number' => 1, 'label' => 'Version 1', 'scheduler_status' => 'optimal', 'school_branch_id' => $id, 'school_semester_id' => "ss-$id", 'created_at' => now(), 'updated_at' => now()]);
            DB::table('timetable_slots')->insert(['id' => "l-$id", 'version_id' => "v-$id", 'school_branch_id' => $id, 'day_of_week' => 'monday', 'start_time' => '07:00:00', 'end_time' => '07:30:00', 'break' => false, 'course_id' => "bio-$id", 'teacher_id' => 'tea-1']);
        }
        $this->activateTeacher('tea-1', 'branch-2');
        $this->paper('exam-swe', 'data', '2026-11-23');

        $data = $this->dataFor('semester-timetable/teacher/schedule');

        $classes = collect($data['classes'])->keyBy('id');
        $this->assertEqualsCanonicalizing(['ss-swe', 'ss-cs', 'ss-old', 'ss-branch-2'], $classes->keys()->all());
        // The same semester has the same key in every class and school, but not in another year.
        $this->assertSame($classes['ss-swe']['semester_key'], $classes['ss-branch-2']['semester_key']);
        $this->assertNotSame($classes['ss-swe']['semester_key'], $classes['ss-old']['semester_key']);
        $this->assertSame(['finished', '2025/2026', 'Software Engineering'], [$classes['ss-old']['status'], $classes['ss-old']['school_year'], $classes['ss-old']['specialty_name']]);
        $this->assertSame('City Campus', $classes['ss-branch-2']['school_branch']['name']);

        $days = collect($data['timetable'])->keyBy('day');
        $this->assertSame(['l-branch-2', 'SWE103'], [$days['monday']['slots'][0]['id'], $days['monday']['slots'][1]['course_code']]);
        $this->assertSame('City Campus', $days['monday']['slots'][0]['school_branch']['name']);
        // This year's lesson and last year's are two, each in its own hall.
        $tuesday = collect($days['tuesday']['slots'])->keyBy('id');
        $this->assertSame(['Hall One', 'Hall Two'], [$tuesday['l-data']['hall_name'], $tuesday['l-old']['hall_name']]);
        $this->assertSame([$classes['ss-old']['semester_key'], ['2026-01-30']], [$tuesday['l-old']['semester_key'], array_column($tuesday['l-old']['classes'], 'ends_on')]);

        $this->assertSame([$classes['ss-swe']['semester_key'], 'first semester'], [$data['papers'][0]['semester_key'], $data['papers'][0]['semester_name']]);
        $this->assertSame('swe', $data['exam_periods'][0]['specialty_id']);

        $this->assertSame(2, $classes['ss-swe']['courses_count']);

        // The school left out is named with the reason, until it opens.
        $closed = fn () => array_map(fn ($c) => [$c['school_branch']['name'], $c['reason']], $this->dataFor('semester-timetable/teacher/schedule')['closed_schools']);
        $this->assertSame([['Closed Campus', 'not_activated']], $closed());
        $this->activateTeacher('tea-1', 'branch-3');
        $this->assertSame([], $closed());
        $slots = fn () => collect($this->dataFor('semester-timetable/teacher/schedule')['timetable'])->flatMap(fn ($d) => $d['slots'])->pluck('id');
        $this->assertContains('l-branch-3', $slots());
        DB::table('teacher_school_branches')->where('id', 'm-branch-3')->update(['status' => 'inactive']);
        $this->assertSame([['Closed Campus', 'deactivated']], $closed());
        $this->assertNotContains('l-branch-3', $slots());
    }

    public function test_semesters_are_one_row_per_class_with_what_the_teacher_gives_it(): void
    {
        $rows = $this->dataFor('school-semester/teacher/semesters');

        // Accounting is not one of the teacher's classes.
        $this->assertSame(['ss-swe', 'ss-cs'], array_column($rows, 'id'));
        $this->assertSame(
            ['first semester', '2026/2027', 'Software Engineering', 'Level 100', '2026-10-05', 'ongoing', true],
            [$rows[0]['semester_name'], $rows[0]['school_year'], $rows[0]['specialty_name'], $rows[0]['level_name'], $rows[0]['start_date'], $rows[0]['status'], $rows[0]['timetable_published']],
        );
        $this->assertSame([['SWE101', 'SWE103'], ['SWE103']], array_map(fn ($r) => array_column($r['courses'], 'course_code'), $rows));
        $this->assertSame(self::BRANCH, $rows[0]['school_branch']);

        // Being put in a specialty brings its other semesters.
        DB::table('teacher_specialty_preferences')->insert(['id' => 'tsp', 'teacher_id' => 'tea-1', 'specialty_id' => 'swe', 'school_branch_id' => 'branch-1']);
        $second = collect($this->dataFor('school-semester/teacher/semesters'))->firstWhere('id', 'ss-swe-2');
        $this->assertSame(['upcoming', 0], [$second['status'], $second['courses_count']]);
    }

    public function test_courses_are_those_assigned_and_those_on_the_timetable(): void
    {
        $groups = $this->dataFor('course/teacher/courses');

        $this->assertSame(['first semester'], array_column($groups, 'semester'));
        [$data, $net] = $groups[0]['courses'];
        $this->assertSame(['SWE101', false, 1], [$data['course_code'], $data['joint_course_status'], $data['weekly_lessons']]);
        $this->assertSame(['SWE103', true], [$net['course_code'], $net['joint_course_status']]);
        $this->assertEqualsCanonicalizing(['Software Engineering', 'Computer Science'], array_column($net['classes'], 'specialty_name'));
        $this->assertSame(self::BRANCH, $net['school_branch']);
    }

    public function test_courses_count_the_current_students_of_their_classes_at_every_school(): void
    {
        DB::table('school_branches')->insert(['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'City Campus', 'abbreviation' => 'CITY']);
        DB::table('teacher_school_branches')->insert(['id' => 'm-2', 'teacher_id' => 'tea-1', 'school_branch_id' => 'branch-2', 'status' => 'active', 'joined_at' => '2026-02-01']);
        DB::table('specialties')->insert(['id' => 'nur', 'specialty_name' => 'Nursing', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-2', 'department_id' => 'computing', 'level_id' => 'lvl-1']);
        foreach (['bio' => 'first', 'care' => 'second'] as $id => $semester) {
            DB::table('courses')->insert(['id' => $id, 'course_code' => strtoupper($id), 'course_title' => $id, 'credit' => 3, 'semester_id' => $semester, 'school_branch_id' => 'branch-2', 'status' => 'active']);
            DB::table('course_specialties')->insert(['id' => "$id-nur", 'course_id' => $id, 'specialty_id' => 'nur', 'school_branch_id' => 'branch-2']);
            DB::table('teacher_course_preferences')->insert(['id' => "tcp-$id", 'teacher_id' => 'tea-1', 'course_id' => $id, 'school_branch_id' => 'branch-2']);
        }
        // Two in Software Engineering and one who left, one in Computer Science, three in Nursing.
        foreach (['swe', 'swe', 'swe-left', 'cs', 'nur', 'nur', 'nur'] as $i => $class) {
            static::insertStudents(['id' => "stu-$i", 'name' => "S$i", 'first_name' => "S$i", 'last_name' => 'L', 'email' => "s$i@example.test", 'password' => 'x', 'username' => "s$i", 'dropout_status' => $class === 'swe-left', 'school_branch_id' => $class === 'nur' ? 'branch-2' : 'branch-1', 'specialty_id' => explode('-', $class)[0], 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'female', 'relationship_id' => 'r', 'student_source_id' => 's']);
        }

        // Not before their account is activated there.
        $this->assertSame(['SWE101', 'SWE103'], array_column($this->dataFor('course/teacher/courses')[0]['courses'], 'course_code'));
        $this->activateTeacher('tea-1', 'branch-2');
        DB::enableQueryLog();
        $groups = $this->dataFor('course/teacher/courses');
        // MySQL refuses a grouped count that also selects the students' own columns; SQLite doesn't.
        $counts = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'from "students"') && str_contains($sql, 'group by'));
        $this->assertNotEmpty($counts);
        $this->assertSame([], $counts->filter(fn ($sql) => str_contains($sql, '"students".*'))->values()->all());

        $this->assertSame(['first semester', 'second semester'], array_column($groups, 'semester'));
        $this->assertSame([['SWE101', 2], ['SWE103', 3], ['BIO', 3]], array_map(fn ($c) => [$c['course_code'], $c['students_count']], $groups[0]['courses']));
        $this->assertEquals(['swe' => 2, 'cs' => 1], array_column($groups[0]['courses'][1]['classes'], 'students_count', 'specialty_id'));
        $this->assertSame(['CARE', 'City Campus'], [$groups[1]['courses'][0]['course_code'], $groups[1]['courses'][0]['school_branch']['name']]);
    }

    public function test_exams_are_those_their_courses_are_written_in(): void
    {
        $groups = $this->dataFor('exam/teacher/exams');
        $this->assertEqualsCanonicalizing(['exam-swe', 'exam-cs'], array_column($groups[0]['exams'], 'exam_id'));
        $swe = collect($groups[0]['exams'])->firstWhere('exam_id', 'exam-swe');
        $this->assertSame(['SWE101', 'SWE103'], array_column($swe['courses'], 'course_code'));
        $this->assertFalse($swe['timetable_created']);
        $this->assertSame(self::BRANCH, $swe['school_branch']);

        $this->paper('exam-acc', 'ledger', '2026-11-24', 'tea-1');
        // Only invigilating: on the Schedule, not among their exams.
        $this->assertNotContains('exam-acc', array_column($this->dataFor('exam/teacher/exams')[0]['exams'], 'exam_id'));
        $this->assertSame(['exam-acc-ledger'], array_column($this->dataFor('exam-timetable/teacher/exam/exam-acc/timetable')['slots'], 'id'));
    }

    public function test_the_timetable_carries_their_papers_and_when_each_class_is_in_exams(): void
    {
        $this->paper('exam-swe', 'data', '2026-11-23');
        $this->paper('exam-acc', 'ledger', '2026-11-24', 'tea-1');
        $this->paper('exam-acc', 'data', '2026-11-26');
        DB::table('courses')->insert(['id' => 'tax', 'course_code' => 'ACC109', 'course_title' => 'Tax', 'credit' => 1, 'semester_id' => 'first', 'school_branch_id' => 'branch-1', 'status' => 'active']);
        $this->paper('exam-acc', 'tax', '2026-11-27');

        $data = $this->dataFor('semester-timetable/teacher/current');

        // Tax is neither their course nor theirs to invigilate.
        $this->assertSame(['exam-swe-data', 'exam-acc-ledger', 'exam-acc-data'], array_column($data['papers'], 'id'));
        [$own, $duty] = $data['papers'];
        $this->assertSame([true, false, ['Hall One', 'Hall Two']], [$own['is_my_course'], $own['is_invigilating'], $own['halls']]);
        // The hall they invigilate in, not the paper's other one.
        $this->assertSame([false, true, ['Hall Two']], [$duty['is_my_course'], $duty['is_invigilating'], $duty['halls']]);
        $this->assertSame('Accounting', $duty['classes'][0]['specialty_name']);
        $this->assertSame(self::BRANCH, $duty['school_branch']);
        $periods = collect($data['exam_periods'])->keyBy('specialty_id');
        $this->assertSame(['2026-11-24', '2026-11-27'], [$periods['acc']['first_day'], $periods['acc']['last_day']]);

        // Once the last paper's day is over, the exam is gone from it.
        Carbon::setTestNow('2026-11-28 08:00:00');
        $this->assertSame([], $this->dataFor('semester-timetable/teacher/current')['papers']);
    }

    public function test_a_paper_written_by_joint_classes_is_one_paper(): void
    {
        $this->paper('exam-swe', 'net', '2026-11-25');
        $this->paper('exam-cs', 'net', '2026-11-25', 'tea-1');

        $papers = $this->dataFor('semester-timetable/teacher/current')['papers'];

        $this->assertCount(1, $papers);
        $this->assertTrue($papers[0]['is_my_course'] && $papers[0]['is_invigilating']);
        $this->assertEqualsCanonicalizing(['Software Engineering', 'Computer Science'], array_column($papers[0]['classes'], 'specialty_name'));
    }

    public function test_an_exam_timetable_has_only_their_own_courses(): void
    {
        $this->paper('exam-swe', 'net', '2026-11-25');
        $this->paper('exam-swe', 'data', '2026-11-23', 'tea-1');
        // Another teacher's course, which they invigilate.
        $this->course('law', 'SWE109', 'Law', 2, ['swe']);
        $this->paper('exam-swe', 'law', '2026-11-24', 'tea-1');

        $data = $this->dataFor('exam-timetable/teacher/exam/exam-swe/timetable');
        $this->assertSame(['exam-swe-data', 'exam-swe-net'], array_column($data['slots'], 'id'));
        $this->assertSame([true, false], array_column($data['slots'], 'is_invigilating'));
        $this->assertSame(['First Semester CA', '2026/2027', self::BRANCH], [$data['exam']['exam_name'], $data['exam']['academic_year'], $data['exam']['school_branch']]);

        $this->getJson('/api/v1/exam-timetable/teacher/exam/exam-acc/timetable')->assertNotFound();
        $this->getJson('/api/v1/exam-timetable/teacher/resit/exam-swe/timetable')->assertNotFound();
    }

    public function test_resits_of_their_classes_are_listed_with_their_timetable(): void
    {
        DB::table('exam_types')->insert(['id' => 'resit-1', 'exam_name' => 'First Semester Resit', 'semester' => 'first', 'type' => 'resit', 'program_name' => 'r1', 'semester_id' => 'first']);
        DB::table('resit_exams')->insert(['id' => 'resit-swe', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'resit-1', 'school_year_id' => 'sy-swe', 'start_date' => '2027-02-08', 'end_date' => '2027-02-09']);
        DB::table('resit_exam_timetable_slots')->insert(['id' => 'rs-1', 'school_branch_id' => 'branch-1', 'resit_exam_id' => 'resit-swe', 'course_id' => 'data', 'date' => '2027-02-08', 'start_time' => '09:00', 'end_time' => '11:00', 'duration' => '2h', 'specialty_id' => 'swe', 'level_id' => 'lvl-1']);

        $resit = collect($this->dataFor('exam/teacher/exams')[0]['exams'])->firstWhere('exam_id', 'resit-swe');
        $this->assertSame(['resit', true], [$resit['exam_kind'], $resit['timetable_created']]);
        $this->assertSame(['rs-1'], array_column($this->dataFor('exam-timetable/teacher/resit/resit-swe/timetable')['slots'], 'id'));

        // The calendar reaches the resit, after the semester; lessons go on.
        $data = $this->dataFor('semester-timetable/teacher/current');
        $this->assertSame('2027-02-08', $data['school_semester']['end_date']);
        $this->assertSame([], $data['exam_periods']);
    }

    public function test_announcements_are_the_teachers_own_and_can_be_marked_seen(): void
    {
        DB::table('labels')->insert(['id' => 'urgent', 'name' => 'urgent', 'icon' => 'alert', 'status' => true, 'color' => '{}']);
        foreach (['mine' => 'tea-1', 'theirs' => 'tea-2'] as $id => $teacher) {
            DB::table('announcements')->insert(['id' => $id, 'title' => $id, 'content' => 'Body', 'status' => 'active', 'published_at' => now()->subHour(), 'expires_at' => now()->addDay(), 'label_id' => 'urgent', 'school_branch_id' => 'branch-1', 'tags' => '[]', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('announcement_recipients')->insert(['id' => "r-$id", 'announcement_id' => $id, 'recipient_id' => $teacher, 'recipient_type' => Teacher::class, 'school_branch_id' => 'branch-1', 'created_at' => now(), 'updated_at' => now()]);
        }

        $rows = $this->dataFor('announcement/teacher/announcements');
        $this->assertSame(['mine'], array_column($rows, 'announcement_id'));
        $this->assertSame(['urgent', self::BRANCH, null], [$rows[0]['announcement']['announcement_label']['name'], $rows[0]['school_branch'], $rows[0]['seen_at']]);

        $this->postJson('/api/v1/announcement/teacher/announcements/mine/seen')->assertOk();
        $this->postJson('/api/v1/announcement/teacher/announcements/theirs/seen')->assertNotFound();
        $this->assertNotNull($this->dataFor('announcement/teacher/announcements')[0]['seen_at']);
    }

    public function test_events_are_those_the_teacher_is_invited_to(): void
    {
        DB::table('event_categories')->insert(['id' => 'cat-1', 'name' => 'Culture', 'status' => true, 'school_branch_id' => 'branch-1']);
        foreach (['mine' => 'tea-1', 'theirs' => 'tea-2'] as $id => $teacher) {
            DB::table('school_events')->insert(['id' => $id, 'title' => $id, 'description' => '-', 'location' => 'Hall', 'organizer' => 'SUG', 'status' => 'active', 'start_date' => now()->addDay(), 'end_date' => now()->addDays(2), 'published_at' => now()->subDay(), 'event_category_id' => 'cat-1', 'school_branch_id' => 'branch-1', 'tags' => '[]', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('event_invitee')->insert(['id' => Str::uuid(), 'event_id' => $id, 'actorable_id' => $teacher, 'actorable_type' => Teacher::class, 'school_branch_id' => 'branch-1']);
        }

        $events = $this->dataFor('school-event/teacher/event-upcoming');
        $this->assertSame([['mine', self::BRANCH]], array_map(fn ($e) => [$e['event_id'], $e['school_branch']], $events));
        $this->assertSame(self::BRANCH, $this->dataFor('school-event/teacher/events/mine')['school_branch']);
        $this->getJson('/api/v1/school-event/teacher/events/theirs')->assertNotFound();
        $this->postJson('/api/v1/school-event/mine/like')->assertOk()->assertJsonPath('data.is_liked', true);
    }

    public function test_only_teachers_get_in(): void
    {
        static::insertStudents(['id' => 'stu-1', 'name' => 'Jane', 'first_name' => 'Jane', 'last_name' => 'D', 'email' => 's@example.com', 'password' => 'x', 'username' => 's', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'female', 'relationship_id' => 'r', 'student_source_id' => 's']);
        $this->activateStudents();
        Sanctum::actingAs(Student::find('stu-1'));

        foreach (['semester-timetable/teacher/current', 'semester-timetable/teacher/schedule', 'school-semester/teacher/semesters', 'course/teacher/courses', 'exam/teacher/exams', 'announcement/teacher/announcements', 'school-event/teacher/event-upcoming'] as $path) {
            $this->getJson("/api/v1/$path")->assertForbidden();
        }
    }
}
