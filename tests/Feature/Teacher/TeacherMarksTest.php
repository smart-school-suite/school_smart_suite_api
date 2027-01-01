<?php

namespace Tests\Feature\Teacher;

use App\Exceptions\AppException;
use App\Http\Resources\ExamCandidateResource;
use App\Jobs\Resit\SyncResitExamJob;
use App\Models\Exam\ExamCandidate;
use App\Models\SchoolBranchSetting;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Teacher;
use App\SchoolBranchSetting\Registry\SettingUpdateRegistry;
use App\Services\Exam\ExamScoreService;
use App\Services\ExamEvaluation\AddCaScoresService;
use App\Services\ExamEvaluation\ExamEvalutionHelperService;
use App\Services\ExamEvaluation\UpdateCaScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ActivatesTeachers;
use Tests\TestCase;

/** Teachers enter the marks of their own courses, when the school's settings let them. */
class TeacherMarksTest extends TestCase
{
    use ActivatesTeachers;
    use RefreshDatabase;

    private const CA = 'exam/teacher/exams/ca/courses/data/marks';
    private const EXAM = 'exam/teacher/exams/final/courses/data/marks';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([SyncResitExamJob::class]);
        Carbon::setTestNow('2027-01-25 09:00:00');

        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'Bright Future', 'type' => 'university', 'country_id' => 'cm']);
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'M']);
        DB::table('levels')->insert(['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't']);
        DB::table('departments')->insert(['id' => 'computing', 'department_name' => 'Computing', 'school_branch_id' => 'branch-1']);
        DB::table('genders')->insert(['id' => 'female', 'name' => 'Female']);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('semesters')->insert(['id' => 'first', 'name' => 'first semester', 'count' => 1, 'program_name' => 's1']);
        DB::table('specialties')->insert(['id' => 'swe', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'computing', 'level_id' => 'lvl-1']);
        DB::table('school_academic_years')->insert(['id' => 'sy', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => 'swe', 'system_academic_year_id' => 'sys-26', 'school_branch_id' => 'branch-1']);
        DB::table('school_semesters')->insert(['id' => 'sem', 'semester_id' => 'first', 'school_year_id' => 'sy', 'school_branch_id' => 'branch-1', 'start_date' => '2026-10-05', 'end_date' => '2027-01-29', 'timetable_published' => true]);

        foreach (['ca' => [30, '2026-11-23'], 'exam' => [100, '2027-01-18']] as $type => [$max, $start]) {
            $exam = $type === 'ca' ? 'ca' : 'final';
            DB::table('exam_types')->insert(['id' => "type-$type", 'exam_name' => "First $type", 'semester' => 'first', 'type' => $type, 'program_name' => $type, 'semester_id' => 'first']);
            DB::table('exams')->insert(['id' => $exam, 'school_branch_id' => 'branch-1', 'exam_type_id' => "type-$type", 'school_year_id' => 'sy', 'max_score' => $max, 'grades_category_id' => "cat-$type", 'start_date' => $start, 'end_date' => $start]);
            DB::table('grade_scale_categories')->insert(['id' => "sys-$type", 'title' => $type, 'status' => 'active', 'exam_type' => $type]);
            DB::table('school_grade_scale_categories')->insert(['id' => "cat-$type", 'max_score' => $max, 'status' => 'active', 'grades_category_id' => "sys-$type", 'school_branch_id' => 'branch-1']);
            foreach ([['A', 4, 'passed', .7, 1], ['C', 2, 'passed', .5, .6999], ['F', 0, 'failed', 0, .4999]] as [$letter, $points, $result, $from, $to]) {
                DB::table('letter_grades')->insertOrIgnore(['id' => "lg-$letter", 'letter_grade' => $letter]);
                DB::table('grade_scales')->insert(['id' => "$type-$letter", 'grade_points' => $points, 'result' => $result, 'resit_result' => $result === 'failed' ? 'resit' : 'no_resit', 'minimum_score' => $from * $max, 'maximum_score' => $to === 1 ? $max : floor($to * $max * 100) / 100, 'performance' => $letter, 'letter_grade_id' => "lg-$letter", 'school_branch_id' => 'branch-1', 'grades_category_id' => "cat-$type"]);
            }
        }
        foreach (['data' => 'tea-1', 'net' => 'tea-2'] as $course => $teacher) {
            DB::table('courses')->insert(['id' => $course, 'course_code' => strtoupper($course), 'course_title' => $course, 'credit' => 3, 'semester_id' => 'first', 'school_branch_id' => 'branch-1', 'status' => 'active']);
            DB::table('course_specialties')->insert(['id' => "cs-$course", 'course_id' => $course, 'specialty_id' => 'swe', 'school_branch_id' => 'branch-1']);
            DB::table('teachers')->insert(['id' => $teacher, 'name' => $teacher, 'first_name' => $teacher, 'last_name' => 'L', 'password' => 'x', 'username' => $teacher, 'email' => "$teacher@example.test", 'gender_id' => 'female']);
            DB::table('teacher_school_branches')->insert(['id' => "m-$teacher", 'teacher_id' => $teacher, 'school_branch_id' => 'branch-1', 'status' => 'active', 'joined_at' => '2026-01-01']);
            DB::table('teacher_course_preferences')->insert(['id' => "tcp-$teacher", 'teacher_id' => $teacher, 'course_id' => $course, 'school_branch_id' => 'branch-1']);
        }
        foreach (['ben' => 'Ben', 'ada' => 'Ada'] as $id => $name) {
            DB::table('students')->insert(['id' => $id, 'name' => $name, 'first_name' => $name, 'last_name' => 'L', 'email' => "$id@example.test", 'password' => 'x', 'username' => $id, 'matricule' => "M-$id", 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'female', 'relationship_id' => 'r', 'student_source_id' => 's']);
            foreach (['ca', 'final'] as $exam) {
                DB::table('exam_candidates')->insert(['id' => "$exam-$id", 'student_id' => $id, 'exam_id' => $exam, 'school_branch_id' => 'branch-1']);
            }
        }
        DB::table('setting_categories')->insert(['id' => 'cat', 'name' => 'Exam', 'key' => 'exam']);
        foreach (['exam.score_entry' => ['string', '"admin"'], 'exam.level_score_entry' => ['json', '[]']] as $key => [$type, $default]) {
            DB::table('setting_definations')->insert(['id' => $key, 'name' => $key, 'key' => $key, 'data_type' => $type, 'setting_category_id' => 'cat', 'default_value' => $default]);
            DB::table('school_branch_settings')->insert(['id' => "s-$key", 'school_branch_id' => 'branch-1', 'setting_defination_id' => $key, 'value' => $default]);
        }
        $this->setting('exam.score_entry', 'teacher');
        $this->activateTeachers();
    }

    private function setting(string $key, mixed $value): void
    {
        app(app(SettingUpdateRegistry::class)->handlers()[$key])
            ->handle(SchoolBranchSetting::find("s-$key"), $value, (object) ['id' => 'branch-1'], null);
        $this->app->forgetScopedInstances();
    }

    private function actAs(string $teacher): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken(Teacher::find($teacher)->createToken('test')->plainTextToken);
    }

    private function save(string $path, array $marks, string $teacher = 'tea-1')
    {
        $this->actAs($teacher);

        return $this->putJson("/api/v1/$path", ['marks' => collect($marks)->map(fn ($mark, $id) => ['candidate_id' => $id, 'mark' => $mark])->values()->all()]);
    }

    private function sheet(string $path = self::CA): array
    {
        $this->actAs('tea-1');

        return $this->getJson("/api/v1/$path")->assertOk()->json('data');
    }

    private function stored(string $candidate, string $course = 'data'): ?array
    {
        $row = DB::table('exam_scores')->where(['candidate_id' => $candidate, 'course_id' => $course])->get();
        $this->assertLessThanOrEqual(1, $row->count());

        return $row->isEmpty() ? null : [(float) $row[0]->score, $row[0]->grade_id];
    }

    public function test_the_sheet_lists_every_candidate_by_name_with_what_is_needed_to_grade_live(): void
    {
        $sheet = $this->sheet();

        $this->assertSame([['ca-ada', 'Ada', 'M-ada', null], ['ca-ben', 'Ben', 'M-ben', null]], array_map(fn ($c) => [$c['candidate_id'], $c['name'], $c['matricule'], $c['mark']], $sheet['candidates']));
        $this->assertEquals([30, null, 30], [$sheet['max_mark'], $sheet['ca_max'], $sheet['total_max']]);
        $this->assertSame(['A', 'C', 'F'], array_column($sheet['grades'], 'letter_grade'));
        $this->assertSame(['can_enter' => true, 'reason' => null], $sheet['entry']);
    }

    public function test_a_ca_mark_is_added_changed_and_removed(): void
    {
        $saved = $this->save(self::CA, ['ca-ada' => 22.5, 'ca-ben' => 9])->assertOk()->json('data');
        $this->assertEquals([22.5, 9], array_column($saved['candidates'], 'mark'));
        $this->assertSame([22.5, 'ca-A'], $this->stored('ca-ada'));
        $this->assertSame([9.0, 'ca-F'], $this->stored('ca-ben'));
        $this->assertSame(0, DB::table('student_resits')->count(), 'A failed CA is not resat.');

        // Saving again, as after a lost connection, changes nothing more.
        $this->save(self::CA, ['ca-ada' => 16])->assertOk();
        $this->save(self::CA, ['ca-ada' => 16])->assertOk();
        $this->assertSame([16.0, 'ca-C'], $this->stored('ca-ada'));

        $this->save(self::CA, ['ca-ada' => null])->assertOk();
        $this->assertNull($this->stored('ca-ada'));
    }

    public function test_an_exam_mark_is_added_to_the_ca_and_a_fail_leads_to_a_resit(): void
    {
        $this->save(self::EXAM, ['final-ada' => 50])->assertStatus(422)->assertJsonPath('errors.title', 'CA Mark Missing');
        $this->save(self::CA, ['ca-ada' => 25, 'ca-ben' => 10])->assertOk();

        $this->save(self::EXAM, ['final-ada' => 50, 'final-ben' => 20])->assertOk();
        $this->assertSame([75.0, 'exam-A'], $this->stored('final-ada'));
        $this->assertSame([30.0, 'exam-F'], $this->stored('final-ben'));
        $this->assertSame(['ben'], DB::table('student_resits')->whereNull('deleted_at')->pluck('student_id')->all());

        $sheet = $this->sheet(self::EXAM);
        $this->assertEquals([70, 30, 100], [$sheet['max_mark'], $sheet['ca_max'], $sheet['total_max']]);
        $this->assertEquals([[25, 50], [10, 20]], array_map(fn ($c) => [$c['ca_mark'], $c['mark']], $sheet['candidates']));

        $this->save(self::EXAM, ['final-ben' => 45])->assertOk();
        $this->assertSame(0, DB::table('student_resits')->whereNull('deleted_at')->count());
        $this->save(self::EXAM, ['final-ben' => 5])->assertOk();
        $this->save(self::EXAM, ['final-ben' => null])->assertOk();
        $this->assertSame(0, DB::table('student_resits')->whereNull('deleted_at')->count(), 'No mark, no resit.');
    }

    public function test_changing_a_ca_mark_changes_the_exam_total_it_is_part_of(): void
    {
        $this->save(self::CA, ['ca-ben' => 10])->assertOk();
        $this->save(self::EXAM, ['final-ben' => 35])->assertOk();
        $this->assertSame([45.0, 'exam-F'], $this->stored('final-ben'));

        $this->save(self::CA, ['ca-ben' => null])->assertStatus(409);
        $this->save(self::CA, ['ca-ben' => 20])->assertOk();
        $this->assertSame([55.0, 'exam-C'], $this->stored('final-ben'));
        $this->assertSame(0, DB::table('student_resits')->whereNull('deleted_at')->count());
        $this->assertEquals(35, $this->sheet(self::EXAM)['candidates'][1]['mark']);

        // The same when the administration changes it.
        $this->setting('exam.score_entry', 'both');
        $score = DB::table('exam_scores')->where('candidate_id', 'ca-ben')->value('id');
        app(UpdateCaScoreService::class)->updateCaScore(['candidate_id' => 'ca-ben', 'scores' => [['score_id' => $score, 'score' => 10]]], (object) ['id' => 'branch-1']);
        $this->assertSame([45.0, 'exam-F'], $this->stored('final-ben'));
    }

    public function test_marks_are_checked_and_saved_all_or_none(): void
    {
        $this->save(self::CA, ['ca-ada' => 20, 'ca-ben' => 31])->assertStatus(422)->assertJsonPath('errors.title', 'Mark Too High');
        $this->save(self::CA, ['ca-ada' => 20, 'final-ben' => 3])->assertNotFound();
        foreach ([-1, 12.345, 'ten'] as $bad) {
            $this->save(self::CA, ['ca-ada' => $bad])->assertStatus(422);
        }
        $this->assertSame(0, DB::table('exam_scores')->count());
    }

    public function test_only_their_own_courses(): void
    {
        $this->save('exam/teacher/exams/ca/courses/net/marks', ['ca-ada' => 20])->assertNotFound();
        $this->save(self::CA, ['ca-ada' => 20], 'tea-2')->assertNotFound();
        $this->getJson('/api/v1/' . self::CA)->assertNotFound();

        Sanctum::actingAs((new Student())->forceFill(['id' => 'ada', 'school_branch_id' => 'branch-1']));
        $this->assertContains($this->putJson('/api/v1/' . self::CA, ['marks' => [['candidate_id' => 'ca-ada', 'mark' => 30]]])->status(), [401, 403]);
        $this->assertSame(0, DB::table('exam_scores')->count());
    }

    public function test_the_school_decides_who_enters_marks_and_can_decide_by_level(): void
    {
        $school = (object) ['id' => 'branch-1'];
        $admin = fn () => app(ExamEvalutionHelperService::class)->getCaExamEvaluationHelperData($school, 'ca-ada');
        $may = function () use ($admin) {
            try {
                $admin();
                $adminMay = true;
            } catch (AppException) {
                $adminMay = false;
            }

            return [$adminMay, $this->save(self::CA, ['ca-ben' => 12])->status() === 200];
        };

        $this->assertSame([false, true], $may());
        $this->setting('exam.score_entry', 'both');
        $this->assertSame([true, true], $may());
        $this->setting('exam.score_entry', 'admin');
        $this->assertSame([true, false], $may());
        $this->setting('exam.score_entry', 'by_level');
        $this->assertSame([true, false], $may(), 'A level left out is the administration\'s.');
        $this->setting('exam.level_score_entry', [['level_id' => 'lvl-1', 'score_entry' => 'teacher']]);
        $this->assertSame([false, true], $may());
        $this->setting('exam.level_score_entry', [['level_id' => 'lvl-1', 'score_entry' => 'both']]);
        $this->assertSame([true, true], $may());

        $this->expectException(AppException::class);
        $this->setting('exam.level_score_entry', [['level_id' => 'lvl-1', 'score_entry' => 'by_level']]);
    }

    public function test_marks_close_once_the_results_are_published_and_can_wait_for_the_exam_to_start(): void
    {
        $reason = fn () => collect($this->examsOf('tea-1'))->firstWhere('exam_id', 'ca')['mark_entry']['reason'];
        $this->assertNull($reason());

        DB::table('exams')->where('id', 'ca')->update(['start_date' => '2027-01-26']);
        $this->assertNull($reason(), 'Off while the feature is being tested.');
        $this->save(self::CA, ['ca-ada' => 20])->assertOk();

        config(['sss.marks_wait_for_exam_start' => true]);
        $this->assertSame('not_started', $reason());
        $this->save(self::CA, ['ca-ada' => 21])->assertStatus(409);

        DB::table('exams')->where('id', 'ca')->update(['start_date' => '2027-01-25']);
        DB::table('exam_result_publications')->insert(['id' => 'pub', 'exam_id' => 'final', 'school_branch_id' => 'branch-1', 'published_at' => now()->subHour()]);
        $this->assertSame('published', $reason(), 'The exam includes this CA.');
        $this->save(self::CA, ['ca-ada' => 20])->assertStatus(409);
    }

    private function examsOf(string $teacher): array
    {
        $this->actAs($teacher);

        return $this->getJson('/api/v1/exam/teacher/exams')->assertOk()->json('data.0.exams');
    }

    public function test_teachers_see_the_grade_scale_of_their_exams_whoever_enters_the_marks(): void
    {
        $this->setting('exam.score_entry', 'admin');
        $this->actAs('tea-1');
        $grades = fn (string $exam) => $this->getJson("/api/v1/exam/teacher/exams/$exam/grades");

        $final = $grades('final')->assertOk()->json('data');
        $this->assertEquals([100, 30], [$final['max_score'], $final['ca_max']]);
        $this->assertSame(['A', 'C', 'F'], array_column($final['grades'], 'letter_grade'));
        $this->assertEquals([30, null], [$grades('ca')->json('data.max_score'), $grades('ca')->json('data.ca_max')]);

        DB::table('exam_types')->insert(['id' => 'type-resit', 'exam_name' => 'First resit', 'semester' => 'first', 'type' => 'resit', 'program_name' => 'r', 'semester_id' => 'first']);
        DB::table('resit_exams')->insert(['id' => 'resit', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'type-resit', 'school_year_id' => 'sy', 'start_date' => '2027-02-08', 'end_date' => '2027-02-09']);
        $this->assertSame([], $grades('resit')->assertOk()->json('data.grades'));
        DB::table('resit_exams')->where('id', 'resit')->update(['max_score' => 100, 'grades_category_id' => 'cat-exam']);
        $this->assertCount(3, $grades('resit')->json('data.grades'));

        $grades('other')->assertNotFound();
        DB::table('exams')->where('id', 'final')->update(['school_branch_id' => 'branch-2']);
        $grades('final')->assertNotFound();
    }

    public function test_the_exams_say_how_many_marks_are_in(): void
    {
        $this->save(self::CA, ['ca-ada' => 20])->assertOk();

        $ca = collect($this->examsOf('tea-1'))->firstWhere('exam_id', 'ca');
        $this->assertSame([2, ['data' => 1]], [$ca['candidates_count'], array_column($ca['courses'], 'marked_count', 'id')]);
        $final = collect($this->examsOf('tea-1'))->firstWhere('exam_id', 'final');
        $this->assertSame(['data' => 0], array_column($final['courses'], 'marked_count', 'id'));
    }

    public function test_a_candidate_is_evaluated_once_every_teacher_has_marked_them(): void
    {
        $evaluated = fn () => (new ExamCandidateResource(ExamCandidate::with(['examScores', 'student', 'exam'])->find('ca-ada')))->resolve()['is_student_evaluated'];

        $this->save(self::CA, ['ca-ada' => 24])->assertOk();
        $this->assertFalse($evaluated());
        $this->assertSame(1, ExamCandidate::find('ca-ada')->pending_courses);
        $this->assertSame(0, DB::table('student_results')->count());

        $this->save('exam/teacher/exams/ca/courses/net/marks', ['ca-ada' => 24], 'tea-2')->assertOk();
        $this->assertTrue($evaluated());
        $this->assertSame(1, DB::table('student_results')->where(['student_id' => 'ada', 'exam_status' => 'passed'])->count());

        $this->save('exam/teacher/exams/ca/courses/net/marks', ['ca-ada' => null], 'tea-2')->assertOk();
        $this->assertFalse($evaluated());
        $this->assertSame(0, DB::table('student_results')->count());
    }

    public function test_the_resit_exam_follows_once_everyone_has_every_mark(): void
    {
        foreach (['data' => 'tea-1', 'net' => 'tea-2'] as $course => $teacher) {
            $this->save("exam/teacher/exams/ca/courses/$course/marks", ['ca-ada' => 20, 'ca-ben' => 20], $teacher)->assertOk();
            Bus::assertNotDispatched(SyncResitExamJob::class);
            $this->save("exam/teacher/exams/final/courses/$course/marks", ['final-ada' => 40, 'final-ben' => 10], $teacher)->assertOk();
        }
        Bus::assertDispatched(SyncResitExamJob::class);
    }

    public function test_with_both_the_administration_adds_the_courses_a_teacher_has_not_marked(): void
    {
        $this->setting('exam.score_entry', 'both');
        $this->save(self::CA, ['ca-ada' => 24])->assertOk();
        $school = (object) ['id' => 'branch-1'];
        $admin = (object) ['id' => 'admin'];

        $this->assertSame(['net'], collect(app(ExamEvalutionHelperService::class)->getCaExamEvaluationHelperData($school, 'ca-ada')['courses'])->pluck('id')->all());
        app(AddCaScoresService::class)->addCaScore(['candidate_id' => 'ca-ada', 'scores' => [['course_id' => 'net', 'score' => 10]]], $school, $admin);

        $this->assertSame([24.0, 'ca-A'], $this->stored('ca-ada'));
        $this->assertSame([10.0, 'ca-F'], $this->stored('ca-ada', 'net'));
        $this->assertSame(0, ExamCandidate::find('ca-ada')->pending_courses);
        $this->assertSame(1, DB::table('student_results')->count());

        app(ExamScoreService::class)->deleteCaExamScoresCandidateId('ca-ada', $school);
        $this->assertNull($this->stored('ca-ada'));
        $this->assertSame([0, 0], [ExamCandidate::find('ca-ada')->pending_courses, DB::table('student_results')->count()]);
    }

    public function test_only_the_administration_reaches_its_scoring_endpoints(): void
    {
        $this->actAs('tea-1');
        foreach ([
            ['post', 'evaluation/ca-scores/create'], ['post', 'evaluation/exam-scores/create'],
            ['put', 'evaluation/ca-scores/update'], ['put', 'evaluation/exam-scores/update'],
            ['delete', 'exam-score/candidate/ca-ada/ca'], ['get', 'exam-score/candidate/ca-ada/exam'],
            ['delete', 'exam-candidate/ca-ada'], ['delete', 'resit-candidate/x'],
            ['post', 'resit-evaluation/resit-scores/create'], ['delete', 'resit-score/candidate/x/resit-exam'],
            ['post', 'resit-results/publish'],
        ] as [$method, $path]) {
            $this->{"{$method}Json"}("/api/v1/$path")->assertUnauthorized();
        }
        $this->assertTrue(DB::table('exam_candidates')->where('id', 'ca-ada')->exists());
    }
}
