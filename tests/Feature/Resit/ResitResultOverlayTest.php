<?php

namespace Tests\Feature\Resit;

use App\Models\Exam\ExamScore;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Services\Exam\StudentExamResult;
use App\Services\Resit\ResitResultOverlay;
use App\Services\ResitExamEvaluation\AddResitScoreService;
use App\Services\ResitExamEvaluation\UpdateResitScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Resit marks never change exam scores: a student's results apply the
 * resit when they are read, so both marks are kept.
 *
 * The student failed Maths and English in the first semester exam, then
 * passed Maths and failed English at the resit.
 */
class ResitResultOverlayTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\ActivatesStudents;

    private object $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (object) ['id' => 'branch-1'];

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('levels')->insert(['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't']);
        DB::table('semesters')->insert(['id' => 'sem-1', 'name' => 'First Semester', 'count' => 1, 'program_name' => 's1']);
        DB::table('exam_types')->insert([
            ['id' => 'fse', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'FSE', 'semester_id' => 'sem-1'],
            ['id' => 'fsc', 'exam_name' => 'First Semester CA', 'semester' => 'first', 'type' => 'ca', 'program_name' => 'FSC', 'semester_id' => 'sem-1'],
            ['id' => 'fsr', 'exam_name' => 'First Semester Resit', 'semester' => 'first', 'type' => 'resit', 'program_name' => 'FSR', 'semester_id' => 'sem-1'],
        ]);
        DB::table('specialties')->insert(['id' => 'swe', 'specialty_name' => 'SWE', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
        DB::table('school_academic_years')->insert(['id' => 'sy', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => 'swe', 'system_academic_year_id' => 'sys', 'school_branch_id' => 'branch-1']);
        DB::table('students')->insert(['id' => 'stu-1', 'name' => 'Ada', 'first_name' => 'Ada', 'last_name' => 'L', 'email' => 'ada@example.com', 'password' => 'x', 'username' => 'ada', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'N', 'name' => 'Fon N', 'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fon', 'school_branch_id' => 'branch-1']);

        foreach (['A', 'C', 'F'] as $letter) {
            DB::table('letter_grades')->insert(['id' => "lg-$letter", 'letter_grade' => $letter]);
        }
        // Each exam has its own grade scale: exam out of 100, CA out of 30, resit out of 100.
        foreach (['exam' => 100, 'ca' => 30, 'resit' => 100] as $scale => $max) {
            DB::table('school_grade_scale_categories')->insert(['id' => "gs-$scale", 'school_branch_id' => 'branch-1', 'grades_category_id' => "sys-$scale", 'max_score' => $max]);
            $this->grade("$scale-A", "gs-$scale", 'A', 4.0, $max * 0.8, $max, 'passed');
            $this->grade("$scale-C", "gs-$scale", 'C', 2.0, $max * 0.5, $max * 0.8 - 0.01, 'passed');
            $this->grade("$scale-F", "gs-$scale", 'F', 0.0, 0, $max * 0.5 - 0.01, 'failed');
        }

        DB::table('courses')->insert([
            ['id' => 'maths', 'course_code' => 'MAT101', 'course_title' => 'Maths', 'credit' => 3, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active'],
            ['id' => 'english', 'course_code' => 'ENG101', 'course_title' => 'English', 'credit' => 3, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active'],
        ]);

        DB::table('exams')->insert([
            ['id' => 'exam', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'fse', 'school_year_id' => 'sy', 'grades_category_id' => 'gs-exam', 'max_score' => 100, 'start_date' => '2027-01-10', 'end_date' => '2027-01-20'],
            ['id' => 'ca', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'fsc', 'school_year_id' => 'sy', 'grades_category_id' => 'gs-ca', 'max_score' => 30, 'start_date' => '2026-11-10', 'end_date' => '2026-11-20'],
        ]);
        DB::table('exam_candidates')->insert([
            ['id' => 'cand-exam', 'school_branch_id' => 'branch-1', 'exam_id' => 'exam', 'student_id' => 'stu-1'],
            ['id' => 'cand-ca', 'school_branch_id' => 'branch-1', 'exam_id' => 'ca', 'student_id' => 'stu-1'],
        ]);
        foreach (['maths' => 30, 'english' => 25] as $course => $score) {
            DB::table('exam_scores')->insert(['id' => "exam-$course", 'school_branch_id' => 'branch-1', 'candidate_id' => 'cand-exam', 'course_id' => $course, 'exam_id' => 'exam', 'grade_id' => 'exam-F', 'score' => $score]);
            DB::table('exam_scores')->insert(['id' => "ca-$course", 'school_branch_id' => 'branch-1', 'candidate_id' => 'cand-ca', 'course_id' => $course, 'exam_id' => 'ca', 'grade_id' => 'ca-F', 'score' => 10]);
            DB::table('student_resits')->insert(['id' => "resit-$course", 'school_branch_id' => 'branch-1', 'student_id' => 'stu-1', 'course_id' => $course, 'exam_id' => 'exam']);
        }

        DB::table('resit_exams')->insert(['id' => 'resit-exam', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'fsr', 'school_year_id' => 'sy', 'grades_category_id' => 'gs-resit', 'max_score' => 100]);
        DB::table('resit_exam_references')->insert(['id' => 'ref', 'school_branch_id' => 'branch-1', 'exam_id' => 'exam', 'resit_exam_id' => 'resit-exam']);
        DB::table('resit_candidates')->insert(['id' => 'rc', 'school_branch_id' => 'branch-1', 'resit_exam_id' => 'resit-exam', 'student_id' => 'stu-1']);
    }

    private function grade(string $id, string $category, string $letter, float $points, float $min, float $max, string $result): void
    {
        DB::table('grade_scales')->insert(['id' => $id, 'school_branch_id' => 'branch-1', 'letter_grade_id' => "lg-$letter", 'grades_category_id' => $category, 'grade_points' => $points, 'minimum_score' => $min, 'maximum_score' => $max, 'result' => $result, 'resit_result' => 'x', 'performance' => $letter]);
    }

    /** Maths 85 (A, passed), English 30 (F, failed). */
    private function writeResit(): void
    {
        app(AddResitScoreService::class)->addStudentResitScores([
            'candidate_id' => 'rc',
            'scores' => [['resit_id' => 'resit-maths', 'score' => 85], ['resit_id' => 'resit-english', 'score' => 30]],
        ], $this->school);
    }

    private function publishResit(): void
    {
        DB::table('resit_result_publications')->insert(['id' => 'pub', 'school_branch_id' => 'branch-1', 'resit_exam_id' => 'resit-exam', 'published_at' => now()->subDay(), 'authorable_id' => 'admin-1', 'authorable_type' => Schooladmin::class]);
    }

    private function storedGrades(): array
    {
        return DB::table('exam_scores')->orderBy('id')->pluck('grade_id', 'id')->all();
    }

    private function scoresOf(string $candidateId)
    {
        return ExamScore::where('candidate_id', $candidateId)->with(['grade.grade', 'course'])->orderBy('course_id')->get();
    }

    public function test_writing_and_updating_resit_scores_leaves_exam_scores_as_they_were(): void
    {
        $before = $this->storedGrades();

        $this->writeResit();
        $this->assertSame($before, $this->storedGrades());
        $this->assertSame(2, DB::table('resit_marks')->count());

        $markId = DB::table('resit_marks')->where('resit_id', 'resit-english')->value('id');
        app(UpdateResitScoreService::class)->updateStudentResitScores([
            'candidate_id' => 'rc',
            'scores' => [['score_id' => $markId, 'score' => 90]],
        ], $this->school);

        $this->assertSame($before, $this->storedGrades());
        $this->assertEquals(90, DB::table('resit_marks')->where('id', $markId)->value('score'));
    }

    public function test_results_show_the_resit_outcome_converted_to_each_exams_scale(): void
    {
        $this->writeResit();

        $exam = app(ResitResultOverlay::class)->apply($this->scoresOf('cand-exam'))->keyBy('course_id');
        $ca = app(ResitResultOverlay::class)->apply($this->scoresOf('cand-ca'))->keyBy('course_id');

        // Maths passed at the resit: A on the exam's scale and on the CA's.
        $this->assertSame('exam-A', $exam['maths']->grade->id);
        $this->assertSame('ca-A', $ca['maths']->grade->id);
        // English failed again: the resit's F.
        $this->assertSame('exam-F', $exam['english']->grade->id);
        $this->assertTrue(ResitResultOverlay::isAdjusted($exam['english']));

        // The exam marks are kept next to the resit.
        $this->assertEquals(30, $exam['maths']->score);
        $this->assertSame('exam-F', $exam['maths']->originalGrade->id);
        $this->assertEquals(85, $exam['maths']->resitMark->score);
    }

    public function test_the_latest_resit_attempt_counts(): void
    {
        $this->writeResit();
        // A later attempt at English, passed.
        DB::table('resit_marks')->insert(['id' => 'later', 'school_branch_id' => 'branch-1', 'candidate_id' => 'rc', 'resit_id' => 'resit-english', 'resit_exam_id' => 'resit-exam', 'grade_id' => 'resit-C', 'score' => 60, 'created_at' => now()->addMonth(), 'updated_at' => now()->addMonth()]);

        $exam = app(ResitResultOverlay::class)->apply($this->scoresOf('cand-exam'))->keyBy('course_id');

        $this->assertSame('exam-C', $exam['english']->grade->id);
    }

    public function test_an_adjusted_score_cannot_be_saved(): void
    {
        $this->writeResit();
        $adjusted = app(ResitResultOverlay::class)->apply($this->scoresOf('cand-exam'))->first();

        $this->expectException(\LogicException::class);
        $adjusted->save();
    }

    public function test_the_student_sees_the_resit_once_its_results_are_published(): void
    {
        $this->writeResit();
        DB::table('exam_result_publications')->insert(['id' => 'exam-pub', 'exam_id' => 'exam', 'school_branch_id' => 'branch-1', 'published_at' => now()->subMonth()]);
        $student = Student::find('stu-1');

        $before = app(StudentExamResult::class)->get($this->school, 'exam', 'stu-1', $student);
        $this->assertSame(['F', 'F'], array_column($before['courses'], 'letter_grade'));
        $this->assertNull($before['original_result']);

        $this->publishResit();
        $after = app(StudentExamResult::class)->get($this->school, 'exam', 'stu-1', $student);
        $courses = collect($after['courses'])->keyBy('course_code');

        $this->assertSame('A', $courses['MAT101']['letter_grade']);
        $this->assertSame('passed', $courses['MAT101']['grade_status']);
        $this->assertTrue($courses['MAT101']['resit_applied']);
        $this->assertSame('F', $courses['MAT101']['original_letter_grade']);
        $this->assertEquals(85, $courses['MAT101']['resit_score']);
        $this->assertSame('First Semester Resit', $courses['MAT101']['resit_exam_name']);
        $this->assertSame('F', $courses['ENG101']['letter_grade']);

        // GPA with the resit: (4 × 3 + 0 × 3) / 6 = 2.00; before it, 0.00.
        $this->assertEquals(2.0, $after['result']['gpa']);
        $this->assertSame(1, $after['result']['courses_passed']);
        $this->assertEquals(0.0, $after['original_result']['gpa']);
    }

    public function test_school_admins_see_the_resit_as_soon_as_it_is_evaluated(): void
    {
        $this->writeResit();

        $result = app(StudentExamResult::class)->get($this->school, 'exam', 'stu-1', Schooladmin::find('admin-1'));

        $this->assertSame('A', collect($result['courses'])->firstWhere('course_code', 'MAT101')['letter_grade']);
    }

    public function test_a_candidate_evaluated_after_the_resit_results_are_out_is_told_then(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->activateStudent('stu-1', 'branch-1');
        $this->publishResit();

        $this->writeResit();

        \Illuminate\Support\Facades\Notification::assertSentTo(Student::find('stu-1'), \App\Notifications\Student\ResitResultsPublished::class);
    }

    public function test_a_candidate_evaluated_before_the_resit_results_are_out_waits_for_them(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->activateStudent('stu-1', 'branch-1');

        $this->writeResit();

        \Illuminate\Support\Facades\Notification::assertNothingSent();
    }
}
