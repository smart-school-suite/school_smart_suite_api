<?php

namespace Tests\Feature\Resit;

use App\Exceptions\AppException;
use App\Jobs\Resit\CreateResitExamJob;
use App\Jobs\Resit\SyncResitExamJob;
use App\Models\ResitExam;
use App\Models\SchoolBranchSetting;
use App\SchoolBranchSetting\Handlers\Resit\ResitLevelScheduleHandler;
use App\SchoolBranchSetting\Handlers\Resit\ResitScheduleHandler;
use App\Services\Resit\ResitScheduleResolver;
use App\Services\ResitExamEvaluation\ResitEvaluationHelperService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Resits written at the end of each semester or at the end of the year,
 * for the whole school or by level.
 */
class EndOfYearResitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('setting_categories')->insert(['id' => 'cat', 'name' => 'Resit Settings', 'key' => 'setting.category.resit']);
        $this->definition('resit.schedule', 'string', 'end_of_semester');
        $this->definition('resit.level_schedule', 'json', []);
        $this->definition('level.start', 'string', 'lt');

        DB::table('semesters')->insert([
            ['id' => 'sem-1', 'name' => 'First Semester', 'count' => 1, 'program_name' => 'first'],
            ['id' => 'sem-2', 'name' => 'Second Semester', 'count' => 2, 'program_name' => 'second'],
        ]);

        DB::table('exam_types')->insert([
            ['id' => 'fse', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'FSE', 'semester_id' => 'sem-1'],
            ['id' => 'sse', 'exam_name' => 'Second Semester Exam', 'semester' => 'second', 'type' => 'exam', 'program_name' => 'SSE', 'semester_id' => 'sem-2'],
            ['id' => 'fsr', 'exam_name' => 'First Semester Resit', 'semester' => 'first', 'type' => 'resit', 'program_name' => 'FSR', 'semester_id' => 'sem-1'],
            ['id' => 'ssr', 'exam_name' => 'Second Semester Resit', 'semester' => 'second', 'type' => 'resit', 'program_name' => 'SSR', 'semester_id' => 'sem-2'],
            ['id' => 'eyr', 'exam_name' => 'End of Year Resit', 'semester' => 'end_of_year', 'type' => 'resit', 'program_name' => 'EYR', 'semester_id' => 'sem-2'],
        ]);

        DB::table('level_types')->insert(['id' => 'lt-id', 'name' => 'Levels', 'program_name' => 'lt', 'description' => 'Levels']);
        foreach (['lvl-100' => 100, 'lvl-200' => 200] as $levelId => $level) {
            DB::table('levels')->insert(['id' => $levelId, 'name' => "Level $level", 'level' => $level, 'program_name' => $levelId, 'level_type_id' => 'lt-id']);
            DB::table('specialties')->insert(['id' => "swe-$level", 'specialty_name' => 'SWE', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => $levelId]);
            DB::table('school_academic_years')->insert(['id' => "sy-$level", 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => "swe-$level", 'system_academic_year_id' => 'sys', 'school_branch_id' => 'branch-1']);

            foreach (['sem-1', 'sem-2'] as $semester) {
                DB::table('school_semesters')->insert(['id' => "ss-$level-$semester", 'start_date' => '2026-09-01', 'end_date' => '2027-01-31', 'school_year_id' => "sy-$level", 'semester_id' => $semester, 'school_branch_id' => 'branch-1']);
                $course = "c-$level-$semester";
                DB::table('courses')->insert(['id' => $course, 'course_code' => strtoupper($course), 'course_title' => $course, 'credit' => 3, 'school_branch_id' => 'branch-1', 'semester_id' => $semester]);
                DB::table('course_specialties')->insert(['id' => (string) Str::uuid(), 'course_id' => $course, 'specialty_id' => "swe-$level", 'school_branch_id' => 'branch-1']);
            }

            foreach (['fse' => 'sem-1', 'sse' => 'sem-2'] as $type => $semester) {
                DB::table('exams')->insert(['id' => "$type-$level", 'exam_type_id' => $type, 'school_year_id' => "sy-$level", 'start_date' => '2027-01-10', 'end_date' => '2027-01-20', 'max_score' => 100, 'school_branch_id' => 'branch-1']);
                DB::table('exam_candidates')->insert(['id' => "cand-$type-$level", 'school_branch_id' => 'branch-1', 'exam_id' => "$type-$level", 'student_id' => "stu-$level"]);
            }
        }
    }

    private function definition(string $key, string $type, mixed $default): void
    {
        DB::table('setting_definations')->insert(['id' => "def-$key", 'name' => $key, 'key' => $key, 'data_type' => $type, 'setting_category_id' => 'cat', 'default_value' => json_encode($default)]);
    }

    private function set(string $key, mixed $value): void
    {
        DB::table('school_branch_settings')->updateOrInsert(
            ['school_branch_id' => 'branch-1', 'setting_defination_id' => "def-$key"],
            ['id' => "set-$key", 'value' => json_encode($value)]
        );
    }

    /** The student of the level fails the semester's course in its exam, and the exam is fully evaluated. */
    private function evaluate(string $type, int $level, bool $failed = true): void
    {
        $semester = $type === 'fse' ? 'sem-1' : 'sem-2';
        DB::table('exam_scores')->insert(['id' => (string) Str::uuid(), 'school_branch_id' => 'branch-1', 'candidate_id' => "cand-$type-$level", 'course_id' => "c-$level-$semester", 'exam_id' => "$type-$level", 'grade_id' => 'g', 'score' => $failed ? 20 : 80]);

        if ($failed) {
            DB::table('student_resits')->insert(['id' => "resit-$type-$level", 'school_branch_id' => 'branch-1', 'student_id' => "stu-$level", 'course_id' => "c-$level-$semester", 'exam_id' => "$type-$level"]);
        }

        CreateResitExamJob::dispatchSync("$type-$level", 'branch-1');
    }

    private function resitExams(int $level): array
    {
        return ResitExam::where('school_year_id', "sy-$level")->orderBy('exam_type_id')->pluck('exam_type_id')->all();
    }

    private function referencedExams(string $resitType, int $level): array
    {
        $resit = ResitExam::where('school_year_id', "sy-$level")->where('exam_type_id', $resitType)->firstOrFail();

        return DB::table('resit_exam_references')->where('resit_exam_id', $resit->id)->orderBy('exam_id')->pluck('exam_id')->all();
    }

    public function test_by_default_each_semester_gets_its_own_resit(): void
    {
        $this->evaluate('fse', 100);
        $this->assertSame(['fsr'], $this->resitExams(100));

        $this->evaluate('sse', 100);
        $this->assertSame(['fsr', 'ssr'], $this->resitExams(100));
        $this->assertSame(['sse-100'], $this->referencedExams('ssr', 100));
    }

    public function test_end_of_year_waits_for_the_second_semester_and_holds_both_semesters(): void
    {
        $this->set('resit.schedule', 'end_of_year');

        $this->evaluate('fse', 100);
        $this->assertSame([], $this->resitExams(100), 'No resit before the second semester exam is evaluated.');

        $this->evaluate('sse', 100);
        $this->assertSame(['eyr'], $this->resitExams(100));
        $this->assertSame(['fse-100', 'sse-100'], $this->referencedExams('eyr', 100));
        $this->assertSame(1, DB::table('resit_candidates')->count());
    }

    public function test_end_of_year_is_created_when_only_the_first_semester_was_failed(): void
    {
        $this->set('resit.schedule', 'end_of_year');

        $this->evaluate('fse', 100);
        $this->evaluate('sse', 100, failed: false);

        $this->assertSame(['eyr'], $this->resitExams(100));
        $this->assertSame(['fse-100'], $this->referencedExams('eyr', 100));
    }

    public function test_end_of_year_waits_while_the_first_semester_is_not_fully_evaluated(): void
    {
        $this->set('resit.schedule', 'end_of_year');
        DB::table('exam_candidates')->insert(['id' => 'cand-late', 'school_branch_id' => 'branch-1', 'exam_id' => 'fse-100', 'student_id' => 'stu-late']);

        $this->evaluate('fse', 100);
        $this->evaluate('sse', 100);
        $this->assertSame([], $this->resitExams(100));

        // The last first semester candidate is evaluated: the year is complete.
        DB::table('exam_scores')->insert(['id' => (string) Str::uuid(), 'school_branch_id' => 'branch-1', 'candidate_id' => 'cand-late', 'course_id' => 'c-100-sem-1', 'exam_id' => 'fse-100', 'grade_id' => 'g', 'score' => 80]);
        CreateResitExamJob::dispatchSync('fse-100', 'branch-1');

        $this->assertSame(['eyr'], $this->resitExams(100));
    }

    public function test_by_level_each_level_follows_its_own_timing(): void
    {
        $this->set('resit.schedule', 'by_level');
        $this->set('resit.level_schedule', [['level_id' => 'lvl-200', 'schedule' => 'end_of_year']]);

        foreach ([100, 200] as $level) {
            $this->evaluate('fse', $level);
            $this->evaluate('sse', $level);
        }

        $this->assertSame(['fsr', 'ssr'], $this->resitExams(100), 'A level without an entry resits each semester.');
        $this->assertSame(['eyr'], $this->resitExams(200));
    }

    public function test_courses_already_in_a_semester_resit_stay_there_when_the_timing_changes(): void
    {
        $this->evaluate('fse', 100);
        $this->set('resit.schedule', 'end_of_year');
        $this->evaluate('sse', 100);

        $this->assertSame(['eyr', 'fsr'], $this->resitExams(100));
        $this->assertSame(['sse-100'], $this->referencedExams('eyr', 100));
    }

    public function test_the_end_of_year_resit_is_synced_and_removed_when_nobody_resits(): void
    {
        $this->set('resit.schedule', 'end_of_year');
        $this->evaluate('fse', 100);
        $this->evaluate('sse', 100);

        // Score updates: the first semester course is passed after all.
        DB::table('student_resits')->where('id', 'resit-fse-100')->delete();
        SyncResitExamJob::dispatchSync('fse-100', 'branch-1');
        $this->assertSame(['sse-100'], $this->referencedExams('eyr', 100));

        DB::table('student_resits')->where('id', 'resit-sse-100')->delete();
        SyncResitExamJob::dispatchSync('sse-100', 'branch-1');
        $this->assertSame([], $this->resitExams(100));
    }

    public function test_the_evaluation_helper_lists_courses_of_both_semesters(): void
    {
        $this->set('resit.schedule', 'end_of_year');
        $this->evaluate('fse', 100);
        $this->evaluate('sse', 100);

        $resit = ResitExam::where('exam_type_id', 'eyr')->firstOrFail();
        DB::table('school_grade_scale_categories')->insert(['id' => 'gsc', 'school_branch_id' => 'branch-1', 'grades_category_id' => 'gc', 'max_score' => 100]);
        DB::table('grade_scales')->insert(['id' => 'g-a', 'school_branch_id' => 'branch-1', 'letter_grade_id' => 'lg', 'grades_category_id' => 'gsc', 'grade_points' => 4, 'minimum_score' => 0, 'maximum_score' => 100, 'result' => 'passed', 'resit_result' => 'passed', 'performance' => 'good']);
        $resit->update(['grades_category_id' => 'gsc']);
        $candidateId = DB::table('resit_candidates')->where('resit_exam_id', $resit->id)->value('id');

        $helper = app(ResitEvaluationHelperService::class)->getResitEvaluationHelper($candidateId, (object) ['id' => 'branch-1']);

        $this->assertTrue($helper['is_end_of_year']);
        $this->assertSame(['First Semester', 'Second Semester'], $helper['courses']->pluck('semester')->all());
        $this->assertSame(['resit-fse-100', 'resit-sse-100'], $helper['courses']->pluck('resit_id')->all());
    }

    public function test_the_settings_are_validated(): void
    {
        $this->set('resit.schedule', 'end_of_semester');
        $this->set('resit.level_schedule', []);
        $this->set('level.start', 'lt');
        $school = (object) ['id' => 'branch-1'];
        $schedule = SchoolBranchSetting::find('set-resit.schedule');
        $levels = SchoolBranchSetting::find('set-resit.level_schedule');

        app(ResitScheduleHandler::class)->handle($schedule, 'end_of_year', $school, null);
        app(ResitLevelScheduleHandler::class)->handle($levels, [['level_id' => 'lvl-100', 'schedule' => 'end_of_year']], $school, null);
        $this->assertSame('end_of_year', app(ResitScheduleResolver::class)->forLevel('branch-1', 'lvl-200'));

        foreach ([
            fn() => app(ResitScheduleHandler::class)->handle($schedule, 'whenever', $school, null),
            fn() => app(ResitLevelScheduleHandler::class)->handle($levels, [['level_id' => 'nope', 'schedule' => 'end_of_year']], $school, null),
            fn() => app(ResitLevelScheduleHandler::class)->handle($levels, [['level_id' => 'lvl-100', 'schedule' => 'never']], $school, null),
            fn() => app(ResitLevelScheduleHandler::class)->handle($levels, [['level_id' => 'lvl-100', 'schedule' => 'end_of_year'], ['level_id' => 'lvl-100', 'schedule' => 'end_of_semester']], $school, null),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('An invalid value was accepted.');
            } catch (AppException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
