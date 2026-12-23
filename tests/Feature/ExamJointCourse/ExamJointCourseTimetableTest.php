<?php

namespace Tests\Feature\ExamJointCourse;

use App\Exceptions\ExamJointCourse\ExamJointCourseSlotConflict;
use App\Exceptions\ExamTimetable\JointCoursesWithoutTime;
use App\Jobs\ExamTimetable\GenerateExamTimetable;
use App\Models\ExamJointCourse\ExamJointCourse;
use App\Models\ExamJointCourse\ExamJointCourseRef;
use App\Models\ExamJointCourse\ExamJointCourseSlot;
use App\Models\Teacher;
use App\Services\ExamJointCourse\ExamJointCourseSync;
use App\Services\ExamJointCourse\ExamJointCourseTimetableService;
use App\Services\ExamTimetable\ExamTimetableGenerationDispatcher;
use App\Services\ExamTimetable\ExamTimetableSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Two specialties (Software Engineering and Networking) share Mathematics.
 * Each has its own final exam in the same week; the joint Mathematics exam
 * gets one time for both.
 */
class ExamJointCourseTimetableTest extends TestCase
{
    use RefreshDatabase;

    private object $school;
    private ExamJointCourseTimetableService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->school = (object) ['id' => 'branch-1'];
        $this->service = app(ExamJointCourseTimetableService::class);

        DB::table('school_branches')->insert(['id' => 'branch-1', 'name' => 'Main', 'abbreviation' => 'M', 'school_id' => 'school-1']);
        DB::table('system_academic_years')->insert(['id' => 'year-2099', 'name' => '2099/2100', 'year_start' => 2099, 'year_end' => 2100]);
        DB::table('semesters')->insert(['id' => 'sem-1', 'name' => 'First Semester', 'count' => 1, 'program_name' => 'HND']);
        DB::table('exam_types')->insert(['id' => 'final', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'HND', 'semester_id' => 'sem-1']);

        foreach (['swe' => 'Software Engineering', 'net' => 'Networking'] as $id => $name) {
            DB::table('specialties')->insert(['id' => $id, 'specialty_name' => $name, 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'dep', 'level_id' => 'lvl']);
            DB::table('school_academic_years')->insert(['id' => "sy-{$id}", 'start_date' => '2099-09-01', 'end_date' => '2100-06-30', 'specialty_id' => $id, 'system_academic_year_id' => 'year-2099', 'school_branch_id' => 'branch-1']);
        }

        // Mathematics is shared; Algorithms is Software Engineering only.
        foreach ([['math', 'Mathematics', ['swe', 'net']], ['algo', 'Algorithms', ['swe']]] as [$id, $title, $specialties]) {
            DB::table('courses')->insert(['id' => $id, 'course_code' => strtoupper($id), 'course_title' => $title, 'credit' => 3, 'school_branch_id' => 'branch-1', 'semester_id' => 'sem-1']);
            foreach ($specialties as $specialty) {
                DB::table('course_specialties')->insert(['id' => (string) Str::uuid(), 'course_id' => $id, 'specialty_id' => $specialty, 'school_branch_id' => 'branch-1']);
            }
        }

        DB::table('hall_types')->insert(['id' => 'type-exam', 'name' => 'Exam hall', 'key' => 'exam.hall']);
        foreach ([['h-big', 'Big Hall', 100], ['h-small', 'Small Hall', 30]] as [$id, $name, $capacity]) {
            DB::table('halls')->insert(['id' => $id, 'name' => $name, 'capacity' => $capacity, 'status' => 'available', 'school_branch_id' => 'branch-1']);
            DB::table('school_hall_types')->insert(['id' => (string) Str::uuid(), 'hall_id' => $id, 'hall_type_id' => 'type-exam', 'school_branch_id' => 'branch-1']);
        }

        // Teacher t-math teaches Mathematics.
        DB::table('teacher_course_preferences')->insert(['id' => 'pref-1', 'teacher_id' => 't-math', 'course_id' => 'math', 'school_branch_id' => 'branch-1']);

        foreach (['swe' => 50, 'net' => 40] as $specialty => $candidates) {
            $examId = "exam-{$specialty}";
            DB::table('exams')->insert(['id' => $examId, 'school_branch_id' => 'branch-1', 'exam_type_id' => 'final', 'school_year_id' => "sy-{$specialty}", 'start_date' => '2099-12-07', 'end_date' => '2099-12-08']);
            for ($i = 0; $i < $candidates; $i++) {
                DB::table('exam_candidates')->insert(['id' => (string) Str::uuid(), 'school_branch_id' => 'branch-1', 'exam_id' => $examId]);
            }
            foreach (['t-math', "t-{$specialty}"] as $teacher) {
                DB::table('exam_invigilators')->insert(['id' => (string) Str::uuid(), 'school_branch_id' => 'branch-1', 'exam_id' => $examId, 'actorable_id' => $teacher, 'actorable_type' => Teacher::class]);
            }
            app(ExamJointCourseSync::class)->forExam('branch-1', $examId);
        }
    }

    private function jointCourse(): ExamJointCourse
    {
        return ExamJointCourse::where('course_id', 'math')->firstOrFail();
    }

    public function test_shared_courses_become_one_joint_exam_linked_to_both_exams(): void
    {
        $this->assertSame(1, ExamJointCourse::count());
        $this->assertSame('final', $this->jointCourse()->exam_type_id);
        $this->assertEqualsCanonicalizing(['exam-swe', 'exam-net'], ExamJointCourseRef::pluck('exam_id')->all());

        // Syncing again changes nothing.
        app(ExamJointCourseSync::class)->forExam('branch-1', 'exam-swe');
        $this->assertSame(2, ExamJointCourseRef::count());

        $term = $this->service->term($this->school, 'year-2099', 'final');
        $this->assertSame(1, $term['summary']['not_configured_count']);
        $this->assertCount(2, $term['courses'][0]['specialties']);
    }

    public function test_generates_times_for_both_specialties_together_and_saves_the_picked_one(): void
    {
        $proposal = $this->service->generate($this->school, $this->jointCourse()->id, [
            'duration' => 120, 'start_time' => '08:00', 'end_time' => '12:00',
        ]);

        $this->assertSame(90, $proposal['candidates']['total']);
        $this->assertCount(2, $proposal['dates']);
        $this->assertNotNull($proposal['recommended_option_id']);
        foreach ($proposal['dates'] as $date) {
            foreach ($date['times'] as $time) {
                $this->assertSame(90, $time['seats_needed']);
                // Only t-swe and t-net may invigilate: t-math teaches the course.
                $this->assertSame(2, $time['invigilators_free']);
            }
        }

        $option = $proposal['dates'][1]['times'][0];
        $result = $this->service->confirmProposal($this->school, $this->jointCourse()->id, $proposal['proposal_id'], $option['option_id']);

        $this->assertSame('configured', $result['course']['status']);
        $this->assertSame($option['date'], $result['course']['slot']['date']);
        $this->assertSame($option['start_time'], $result['course']['slot']['start_time']);
        $this->assertSame(1, ExamJointCourseSlot::count());
    }

    public function test_picking_again_replaces_the_single_time(): void
    {
        $id = $this->jointCourse()->id;
        $this->service->saveSlot($this->school, $id, ['date' => '2099-12-07', 'start_time' => '08:00', 'end_time' => '10:00']);
        $this->service->saveSlot($this->school, $id, ['date' => '2099-12-08', 'start_time' => '10:00', 'end_time' => '12:00']);

        $this->assertSame(1, ExamJointCourseSlot::count());
        $this->assertSame('2099-12-08', $this->service->show($this->school, $id)['slot']['date']);

        $this->service->removeSlot($this->school, $id);
        $this->assertSame('not_configured', $this->service->show($this->school, $id)['status']);
    }

    public function test_a_time_outside_a_linked_exam_period_is_refused(): void
    {
        try {
            $this->service->saveSlot($this->school, $this->jointCourse()->id, ['date' => '2099-12-09', 'start_time' => '08:00', 'end_time' => '10:00']);
            $this->fail('A date outside the exam periods was saved.');
        } catch (ExamJointCourseSlotConflict $conflict) {
            $this->assertSame('date', $conflict->conflicts()[0]['type']);
        }
        $this->assertSame(0, ExamJointCourseSlot::count());
    }

    public function test_times_when_the_students_sit_another_active_exam_are_not_offered(): void
    {
        // Software Engineering's active timetable has Algorithms on Monday 08:00 – 10:00.
        DB::table('exam_timetable_versions')->insert(['id' => 'v1', 'version_number' => 1, 'label' => 'Version 1', 'exam_id' => 'exam-swe', 'school_branch_id' => 'branch-1', 'scheduler_status' => 'optimal']);
        DB::table('exam_timetable_slots')->insert(['id' => 's1', 'date' => '2099-12-07', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'course_id' => 'algo', 'version_id' => 'v1', 'exam_id' => 'exam-swe', 'school_branch_id' => 'branch-1']);

        $proposal = $this->service->generate($this->school, $this->jointCourse()->id, ['duration' => 120, 'start_time' => '08:00', 'end_time' => '12:00']);
        $monday = collect($proposal['dates'])->firstWhere('date', '2099-12-07');

        $this->assertSame(['10:00'], array_column($monday['times'], 'start_time'));

        $this->expectException(ExamJointCourseSlotConflict::class);
        $this->service->saveSlot($this->school, $this->jointCourse()->id, ['date' => '2099-12-07', 'start_time' => '09:00', 'end_time' => '11:00']);
    }

    public function test_terms_list_every_exam_even_before_it_has_joint_exams(): void
    {
        // A mid-semester exam whose exams were created before joint exams
        // existed: no joint exam records yet, so it used to be missing.
        DB::table('exam_types')->insert(['id' => 'ca', 'exam_name' => 'Continuous Assessment', 'semester' => 'first', 'type' => 'ca', 'program_name' => 'HND', 'semester_id' => 'sem-1']);
        DB::table('exams')->insert(['id' => 'exam-ca-swe', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'ca', 'school_year_id' => 'sy-swe', 'start_date' => '2099-11-02', 'end_date' => '2099-11-03']);

        $terms = collect($this->service->terms($this->school))->keyBy('id');

        $this->assertSame(['year-2099:ca', 'year-2099:final'], $terms->keys()->sort()->values()->all());

        $final = $terms['year-2099:final'];
        $this->assertSame('First Semester Exam · 2099/2100', $final['label']);
        $this->assertSame(2, $final['exam_count']);
        $this->assertSame(1, $final['joint_course_count']);
        $this->assertSame(0, $final['configured_count']);
        $this->assertSame(1, $final['not_configured_count']);

        $ca = $terms['year-2099:ca'];
        $this->assertSame('Continuous Assessment · 2099/2100', $ca['label']);
        $this->assertSame('First Semester', $ca['semester']);
        $this->assertSame(1, $ca['exam_count']);
        $this->assertSame(0, $ca['joint_course_count']);

        // Linking the exam afterwards turns its shared course into a joint exam.
        app(ExamJointCourseSync::class)->forExam('branch-1', 'exam-ca-swe');
        $this->assertSame(1, collect($this->service->terms($this->school))->firstWhere('id', 'year-2099:ca')['joint_course_count']);
    }

    public function test_terms_are_empty_only_when_there_are_no_exams(): void
    {
        DB::table('exam_jc_refs')->delete();
        DB::table('exam_jcs')->delete();
        DB::table('exams')->delete();

        $this->assertSame([], $this->service->terms($this->school));
    }

    public function test_exam_timetable_generation_waits_until_every_joint_course_has_a_time(): void
    {
        Queue::fake();
        $dispatcher = app(ExamTimetableGenerationDispatcher::class);
        $user = (object) ['id' => 'admin-1'];

        try {
            $dispatcher->dispatch($this->school, ['exam_id' => 'exam-swe'], $user);
            $this->fail('Generation should be refused while Mathematics has no joint exam time.');
        } catch (JointCoursesWithoutTime $missing) {
            $this->assertSame('/exam/joint-course-timetable', $missing->getPath());
            $this->assertSame(['math'], array_column($missing->courses(), 'course_id'));
            $this->assertStringContainsString('Mathematics', $missing->getDescription());
        }
        // Refused before anything was created.
        $this->assertSame(0, DB::table('exam_timetable_versions')->count());
        Queue::assertNothingPushed();

        $this->service->saveSlot($this->school, $this->jointCourse()->id, ['date' => '2099-12-07', 'start_time' => '08:00', 'end_time' => '10:00']);

        $version = $dispatcher->dispatch($this->school, ['exam_id' => 'exam-swe'], $user);
        $this->assertSame('exam-swe', $version->exam_id);
        Queue::assertPushed(GenerateExamTimetable::class);
    }

    public function test_joint_courses_are_listed_as_a_read_only_constraint(): void
    {
        $joint = collect(app(ExamTimetableSetupService::class)->constraints())
            ->flatMap(fn(array $category) => $category['constraints'])
            ->firstWhere('key', 'required_joint_course_periods');

        $this->assertSame('Joint Courses', $joint['name']);
        $this->assertTrue($joint['read_only']);
    }

    public function test_times_are_found_when_only_one_specialty_has_its_exam_and_no_invigilators_yet(): void
    {
        // Networking takes Mathematics but has no exam yet; Software Engineering's
        // exam was just created, so it has candidates but no invigilators.
        DB::table('exam_jc_refs')->where('exam_id', 'exam-net')->delete();
        DB::table('exams')->where('id', 'exam-net')->delete();
        DB::table('exam_invigilators')->delete();

        $proposal = $this->service->generate($this->school, $this->jointCourse()->id, [
            'duration' => 120, 'start_time' => '08:00', 'end_time' => '12:00',
        ]);

        $this->assertSame(['Networking'], array_column($proposal['specialties_without_exam'], 'label'));
        $this->assertSame(50, $proposal['candidates']['total']);
        $this->assertFalse($proposal['checks']['invigilators']);
        $this->assertNotNull($proposal['checks']['invigilators_message']);
        $this->assertGreaterThan(0, $proposal['summary']['option_count']);

        $option = $proposal['dates'][0]['times'][0];
        $this->service->confirmProposal($this->school, $this->jointCourse()->id, $proposal['proposal_id'], $option['option_id']);
        $this->assertSame(1, ExamJointCourseSlot::count());
    }

    public function test_when_no_time_works_the_reason_is_given(): void
    {
        // The only invigilators left teach Mathematics, so none may invigilate it.
        DB::table('exam_invigilators')->where('actorable_id', '!=', 't-math')->delete();

        $proposal = $this->service->generate($this->school, $this->jointCourse()->id, [
            'duration' => 120, 'start_time' => '08:00', 'end_time' => '12:00',
        ]);

        $this->assertTrue($proposal['checks']['invigilators']);
        $this->assertSame(0, $proposal['summary']['option_count']);
        $this->assertStringContainsString('invigilators', $proposal['dates'][0]['message']);
        $this->assertStringContainsString('teach the course', $proposal['summary']['message']);
    }

    public function test_an_exam_that_was_never_linked_is_linked_when_finding_times(): void
    {
        // Networking's exam exists, but the job that links new exams has not run.
        DB::table('exam_jc_refs')->where('exam_id', 'exam-net')->delete();

        $proposal = $this->service->generate($this->school, $this->jointCourse()->id, [
            'duration' => 120, 'start_time' => '08:00', 'end_time' => '12:00',
        ]);

        $this->assertSame([], $proposal['specialties_without_exam']);
        $this->assertSame(90, $proposal['candidates']['total']);
        $this->assertSame(2, ExamJointCourseRef::count());
    }

    public function test_an_exam_that_was_never_linked_is_linked_when_the_term_is_opened(): void
    {
        DB::table('exam_jc_refs')->where('exam_id', 'exam-net')->delete();

        $course = $this->service->term($this->school, 'year-2099', 'final')['courses'][0];

        $this->assertSame([], $course['specialties_without_exam']);
        $this->assertCount(2, $course['specialties']);
    }

    public function test_a_specialty_whose_exam_is_for_another_academic_year_is_told_so(): void
    {
        DB::table('exam_jc_refs')->where('exam_id', 'exam-net')->delete();
        DB::table('system_academic_years')->insert(['id' => 'year-2100', 'name' => '2100/2101', 'year_start' => 2100, 'year_end' => 2101]);
        DB::table('school_academic_years')->insert(['id' => 'sy-net-next', 'start_date' => '2100-09-01', 'end_date' => '2101-06-30', 'specialty_id' => 'net', 'system_academic_year_id' => 'year-2100', 'school_branch_id' => 'branch-1']);
        DB::table('exams')->where('id', 'exam-net')->update(['school_year_id' => 'sy-net-next']);

        $missing = $this->service->show($this->school, $this->jointCourse()->id)['specialties_without_exam'][0];

        $this->assertSame('other_year', $missing['reason']);
        $this->assertSame('Its First Semester Exam is for 2100/2101, not 2099/2100.', $missing['message']);
    }

    public function test_a_specialty_with_no_exam_is_told_so(): void
    {
        DB::table('exam_jc_refs')->where('exam_id', 'exam-net')->delete();
        DB::table('exams')->where('id', 'exam-net')->delete();

        $missing = $this->service->show($this->school, $this->jointCourse()->id)['specialties_without_exam'][0];

        $this->assertSame('no_exam', $missing['reason']);
        $this->assertSame('It has no First Semester Exam for 2099/2100 yet.', $missing['message']);
    }

    public function test_exam_periods_that_do_not_overlap_are_named(): void
    {
        DB::table('exams')->where('id', 'exam-net')->update(['start_date' => '2099-12-10', 'end_date' => '2099-12-11']);

        $proposal = $this->service->generate($this->school, $this->jointCourse()->id, [
            'duration' => 120, 'start_time' => '08:00', 'end_time' => '12:00',
        ]);

        $this->assertSame(0, $proposal['summary']['option_count']);
        $this->assertStringContainsString("don't share a day", $proposal['summary']['message']);
        $this->assertStringContainsString('Networking', $proposal['summary']['message']);
        $this->assertStringContainsString('10 Dec – 11 Dec 2099', $proposal['summary']['message']);
    }

    public function test_exam_periods_that_share_no_day_are_moved_together_within_the_exam_rules(): void
    {
        // A semester exam is only edited alongside its semester's CA.
        DB::table('exam_types')->insert(['id' => 'ca', 'exam_name' => 'First Semester CA', 'semester' => 'first', 'type' => 'ca', 'program_name' => 'HND', 'semester_id' => 'sem-1']);
        foreach (['swe', 'net'] as $specialty) {
            DB::table('exams')->insert(['id' => "ca-{$specialty}", 'school_branch_id' => 'branch-1', 'exam_type_id' => 'ca', 'school_year_id' => "sy-{$specialty}", 'start_date' => '2099-11-02', 'end_date' => '2099-11-03']);
        }
        DB::table('exams')->where('id', 'exam-net')->update(['start_date' => '2099-12-14', 'end_date' => '2099-12-15']);

        $plan = $this->service->dateFix($this->school, $this->jointCourse()->id);

        // One exam moves, keeping its two days, onto the other's.
        $this->assertNull($plan['shared']);
        $this->assertCount(1, $plan['fix']['changes']);
        $this->assertSame(['start_date' => '2099-12-07', 'end_date' => '2099-12-08'], $plan['fix']['shared']);
        $this->assertSame(['start_date' => '2099-12-07', 'end_date' => '2099-12-08'], $plan['fix']['changes'][0]['to']);

        $result = $this->service->applyDateFix($this->school, $this->jointCourse()->id, $plan['fix']['token'], null);

        $this->assertStringContainsString('now share 7 Dec – 8 Dec 2099', $result['message']);
        $moved = $plan['fix']['changes'][0]['exam_id'];
        $this->assertSame('2099-12-07', substr((string) DB::table('exams')->where('id', $moved)->value('start_date'), 0, 10));

        $proposal = $this->service->generate($this->school, $this->jointCourse()->id, [
            'duration' => 120, 'start_time' => '08:00', 'end_time' => '12:00',
        ]);
        $this->assertGreaterThan(0, $proposal['summary']['option_count']);
    }

    public function test_an_exam_whose_results_are_published_is_not_moved(): void
    {
        DB::table('exams')->where('id', 'exam-net')->update(['start_date' => '2099-12-14', 'end_date' => '2099-12-15']);
        DB::table('exam_result_publications')->insert(['id' => (string) Str::uuid(), 'school_branch_id' => 'branch-1', 'exam_id' => 'exam-swe']);

        $plan = $this->service->dateFix($this->school, $this->jointCourse()->id);

        $this->assertSame('exam-net', $plan['fix']['changes'][0]['exam_id']);

        DB::table('exam_result_publications')->insert(['id' => (string) Str::uuid(), 'school_branch_id' => 'branch-1', 'exam_id' => 'exam-net']);
        $plan = $this->service->dateFix($this->school, $this->jointCourse()->id);

        $this->assertNull($plan['fix']);
        $this->assertStringContainsString("can't move", $plan['blocked'][0]);
    }

    public function test_a_fix_is_applied_only_as_it_was_shown(): void
    {
        DB::table('exams')->where('id', 'exam-net')->update(['start_date' => '2099-12-14', 'end_date' => '2099-12-15']);
        $token = $this->service->dateFix($this->school, $this->jointCourse()->id)['fix']['token'];
        DB::table('exams')->where('id', 'exam-net')->update(['start_date' => '2099-12-20', 'end_date' => '2099-12-22']);

        try {
            $this->service->applyDateFix($this->school, $this->jointCourse()->id, $token, null);
            $this->fail('A stale fix was applied.');
        } catch (\App\Exceptions\AppException $e) {
            $this->assertSame(409, $e->getCode());
        }
        $this->assertSame('2099-12-20', substr((string) DB::table('exams')->where('id', 'exam-net')->value('start_date'), 0, 10));
    }
}
