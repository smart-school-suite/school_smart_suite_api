<?php

namespace Tests\Feature\SemesterTimetable;

use App\Exceptions\AppException;
use App\Models\SemesterTimetable\SemesterTimetableVersion;
use App\Models\Teacher;
use App\Services\ResitTimetable\Support\ActiveExamSessions;
use App\Services\ExamTimetable\Support\ExamActiveCommitments;
use App\Models\ExamTimetable\ExamInvigilator;
use App\Services\SemesterTimetable\ActivateSemesterTimetableService;
use App\Services\SemesterTimetable\Support\ActiveCommitments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A teacher can only be in one place. What they are booked for in another
 * branch blocks them here, whichever institution it is, and nothing about
 * that booking but its time is shown to another institution.
 */
class TeacherAcrossBranchesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-01 08:00:00');
        DB::table('school_branches')->insert([
            ['id' => 'here', 'school_id' => 's1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'sister', 'school_id' => 's1', 'name' => 'Annex', 'abbreviation' => 'AN'],
            ['id' => 'foreign', 'school_id' => 's2', 'name' => 'Secret College', 'abbreviation' => 'SC'],
        ]);
        $this->ensureTeachers(['t', 'u'], 'here');
        $this->addTeacherToBranch('t', 'sister');
        $this->addTeacherToBranch('t', 'foreign');
        $this->semester('ours', 'here', '2026-09-01', '2027-01-31');
    }

    private function semester(string $id, string $branch, string $start, string $end): void
    {
        DB::table('school_semesters')->insert(['id' => $id, 'start_date' => $start, 'end_date' => $end, 'semester_id' => 's', 'school_year_id' => 'y', 'school_branch_id' => $branch]);
        DB::table('timetable_versions')->insert(['id' => "v-{$id}", 'version_number' => 1, 'label' => 'Version 1', 'scheduler_status' => 'optimal', 'school_semester_id' => $id, 'school_branch_id' => $branch]);
    }

    private function lesson(string $semester, string $branch, string $day, string $start, string $end, string $teacher = 't'): void
    {
        DB::table('courses')->insertOrIgnore(['id' => "c-{$branch}", 'course_code' => "C-{$branch}", 'course_title' => "Private course of {$branch}", 'credit' => 3, 'status' => 'active', 'semester_id' => 's', 'school_branch_id' => $branch]);
        DB::table('timetable_slots')->insert(['id' => uniqid('slot', true), 'version_id' => "v-{$semester}", 'teacher_id' => $teacher, 'course_id' => "c-{$branch}", 'hall_id' => 'h', 'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end, 'school_branch_id' => $branch]);
    }

    private function jointLesson(string $semester, string $branch, string $day, string $start, string $end): void
    {
        DB::table('semester_joint_courses')->insert(['id' => 'jc', 'school_branch_id' => $branch, 'semester_id' => 's', 'course_id' => 'x', 'school_year_id' => 'y']);
        DB::table('semester_joint_course_refs')->insert(['id' => 'jr', 'semester_joint_course_id' => 'jc', 'school_semester_id' => $semester, 'school_branch_id' => $branch]);
        DB::table('joint_course_slots')->insert(['id' => 'js', 'semester_joint_course_id' => 'jc', 'teacher_id' => 't', 'hall_id' => 'h', 'day' => $day, 'start_time' => $start, 'end_time' => $end, 'school_branch_id' => $branch]);
    }

    private function busy(): array
    {
        return collect(app(ActiveCommitments::class)->busyPeriodsForGeneration('here', 'ours', ['t', 'u'], [])['teacher_busy_periods'])
            ->map(fn(array $period) => implode(' ', [$period['teacher_id'], $period['day'], $period['start_time'], $period['end_time']]))
            ->sort()->values()->all();
    }

    /** Activates a generated version of our semester with these lessons. */
    private function activate(array $slots, string $branch = 'here', string $semester = 'ours', ?callable $meanwhile = null): array
    {
        $service = new class(app(ActiveCommitments::class), $slots, $meanwhile) extends ActivateSemesterTimetableService {
            public function __construct(ActiveCommitments $commitments, private array $slots, private $meanwhile)
            {
                parent::__construct($commitments);
            }

            protected function generatedSlots(object $currentSchool, SemesterTimetableVersion $version): Collection
            {
                $slots = collect($this->slots)->map(fn(array $slot) => ActiveCommitments::normalize([
                    'course_id' => 'mine', 'course_name' => 'Algorithms', 'hall_id' => 'our-hall', 'teacher_name' => 'Teacher t', ...$slot,
                ], 'regular'));
                // What another branch does right after the timetable was first read.
                if ($run = $this->meanwhile) {
                    $this->meanwhile = null;
                    $run($this);
                }

                return $slots;
            }

            public function setSlots(array $slots): void
            {
                $this->slots = $slots;
            }
        };

        return $service->activate((object) ['id' => $branch], "v-{$semester}");
    }

    private function conflicts(callable $action): array
    {
        try {
            $action();
        } catch (\App\Exceptions\SemesterTimetable\TimetableActivationConflict $e) {
            return $e->conflicts();
        }
        $this->fail('Expected a conflict.');
    }

    public function test_generation_treats_lessons_in_other_branches_as_busy(): void
    {
        $this->semester('theirs', 'sister', '2026-09-15', '2027-02-15');
        $this->semester('college', 'foreign', '2026-09-15', '2027-02-15');
        $this->lesson('theirs', 'sister', 'monday', '08:00', '10:00');
        $this->lesson('college', 'foreign', 'tuesday', '09:30', '11:00');
        $this->jointLesson('college', 'foreign', 'friday', '14:00', '16:00');
        // Another teacher's lessons there are nothing to us.
        $this->lesson('theirs', 'sister', 'monday', '12:00', '13:00', 'someone-else');

        $this->assertSame(['t friday 14:00 16:00', 't monday 08:00 10:00', 't tuesday 09:30 11:00'], $this->busy());
    }

    public function test_only_semesters_that_overlap_on_that_weekday_count(): void
    {
        $this->semester('ended', 'sister', '2026-01-01', '2026-09-20'); // Over, though ours had started.
        $this->semester('next', 'sister', '2027-02-01', '2027-06-30');
        $this->semester('tail', 'foreign', '2027-01-30', '2027-06-30'); // Shares only Saturday 30 and Sunday 31 January.
        $this->lesson('ended', 'sister', 'monday', '08:00', '10:00');
        $this->lesson('next', 'sister', 'tuesday', '08:00', '10:00');
        $this->lesson('tail', 'foreign', 'monday', '10:00', '12:00');
        $this->lesson('tail', 'foreign', 'saturday', '10:00', '12:00');

        $this->assertSame(['t saturday 10:00 12:00'], $this->busy());
    }

    public function test_another_institution_shows_nothing_but_the_time(): void
    {
        $this->semester('theirs', 'sister', '2026-09-15', '2027-02-15');
        $this->semester('college', 'foreign', '2026-09-15', '2027-02-15');
        $this->lesson('theirs', 'sister', 'monday', '08:00', '10:00');
        $this->lesson('college', 'foreign', 'tuesday', '08:00', '10:00');

        $elsewhere = app(ActiveCommitments::class)->teacherLessonsElsewhere('here', ['t'], ['ours']);

        $this->assertStringNotContainsString('Private course', $elsewhere->toJson());
        $this->assertStringNotContainsString('Secret', $elsewhere->toJson());
        $this->assertSame(['monday' => 'the Annex branch', 'tuesday' => 'another institution'], $elsewhere->pluck('source', 'day')->all());
        $this->assertSame([null], $elsewhere->pluck('hall_id')->unique()->all());
    }

    public function test_activation_refuses_a_teacher_booked_elsewhere_since_generation(): void
    {
        $this->semester('college', 'foreign', '2026-09-15', '2027-02-15');
        $this->lesson('college', 'foreign', 'monday', '09:00', '11:00');

        $conflicts = $this->conflicts(fn() => $this->activate([['teacher_id' => 't', 'day' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00']]));

        $this->assertSame(['teacher', 'other_branch'], [$conflicts[0]['type'], $conflicts[0]['against']]);
        $this->assertStringContainsString('teaches at another institution 09:00', $conflicts[0]['message']);
        $this->assertStringNotContainsString('Private', json_encode($conflicts));
        $this->assertStringNotContainsString('Secret', json_encode($conflicts));
        $this->assertSame(0, DB::table('timetable_slots')->where('school_branch_id', 'here')->count());

        // Back to back is no conflict.
        $this->activate([['teacher_id' => 't', 'day' => 'monday', 'start_time' => '07:00', 'end_time' => '09:00']]);
        $this->assertSame(1, DB::table('timetable_slots')->where('school_branch_id', 'here')->count());
        $this->assertSame('timetable_available', json_decode(DB::table('notifications')->where('notifiable_id', 't')->sole()->data)->type, 'the refused activation told nobody');
    }

    public function test_two_branches_cannot_activate_the_same_hours(): void
    {
        $this->semester('theirs', 'sister', '2026-09-15', '2027-02-15');
        $slots = [['teacher_id' => 't', 'day' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00']];

        // The sister branch activates after we read our timetable but before we write it.
        $conflicts = $this->conflicts(fn() => $this->activate($slots, meanwhile: fn() => $this->activate($slots, 'sister', 'theirs')));

        $this->assertSame('other_branch', $conflicts[0]['against']);
        $this->assertSame(['sister'], DB::table('timetable_slots')->pluck('school_branch_id')->all());
    }

    public function test_a_timetable_changed_during_activation_is_retried(): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessage('The timetable changed while it was being activated.');

        $this->activate(
            [['teacher_id' => 't', 'day' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00']],
            meanwhile: fn($service) => $service->setSlots([['teacher_id' => 'u', 'day' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00']]),
        );
    }

    public function test_a_teacher_who_left_cannot_be_timetabled(): void
    {
        DB::table('teacher_school_branches')->where('teacher_id', 't')->where('school_branch_id', 'here')->update(['left_at' => now()]);

        $this->expectException(AppException::class);
        $this->expectExceptionMessage('Timetable uses teachers who left the branch.');
        $this->activate([['teacher_id' => 't', 'day' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00']]);
    }

    public function test_regenerating_ignores_the_semesters_own_timetable(): void
    {
        $this->lesson('ours', 'here', 'monday', '08:00', '10:00');

        $this->assertSame([], $this->busy());
    }

    public function test_the_lookup_takes_the_same_queries_for_any_number_of_teachers(): void
    {
        $this->semester('college', 'foreign', '2026-09-15', '2027-02-15');
        $count = function (array $ids): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(ActiveCommitments::class)->teacherLessonsElsewhere('here', $ids, ['ours']);

            return count(DB::getQueryLog());
        };
        $this->lesson('college', 'foreign', 'monday', '08:00', '09:00');
        $one = $count(['t']);
        $ids = array_map(fn(int $i) => "many-{$i}", range(1, 40));
        $this->ensureTeachers($ids, 'foreign');
        foreach ($ids as $id) {
            $this->lesson('college', 'foreign', 'monday', '08:00', '09:00', $id);
        }

        $this->assertSame($one, $count(['t', ...$ids]));
    }

    public function test_invigilation_in_another_branch_makes_the_invigilator_busy(): void
    {
        DB::table('exam_timetable_versions')->insert(['id' => 'ev', 'version_number' => 1, 'label' => 'V1', 'exam_id' => 'their-exam', 'school_branch_id' => 'foreign']);
        DB::table('exam_timetable_slots')->insert(['id' => 'es', 'date' => '2026-12-07', 'start_time' => '08:00', 'end_time' => '10:00', 'course_id' => 'c-secret', 'version_id' => 'ev', 'exam_id' => 'their-exam', 'school_branch_id' => 'foreign']);
        $theirs = ExamInvigilator::create(['school_branch_id' => 'foreign', 'exam_id' => 'their-exam', 'actorable_id' => 't', 'actorable_type' => Teacher::class]);
        $colleague = ExamInvigilator::create(['school_branch_id' => 'foreign', 'exam_id' => 'their-exam', 'actorable_id' => 'their-colleague', 'actorable_type' => Teacher::class]);
        foreach ([$theirs, $colleague] as $i => $invigilator) {
            DB::table('exam_session_invigs')->insert(['id' => "si{$i}", 'exam_slot_id' => 'es', 'invigilator_id' => $invigilator->id, 'school_branch_id' => 'foreign']);
        }
        $mine = ExamInvigilator::create(['school_branch_id' => 'here', 'exam_id' => 'our-exam', 'actorable_id' => 't', 'actorable_type' => Teacher::class]);

        $busy = app(ExamActiveCommitments::class)->busyPeriodsForGeneration('here', 'our-exam', '2026-12-01', '2026-12-20', [], ExamInvigilator::where('exam_id', 'our-exam')->get());
        $this->assertSame([[$mine->id, '2026-12-07', '08:00', '10:00']], collect($busy['invigilator_busy_periods'])->map(fn(array $p) => [$p['invigilator_id'], $p['date'], $p['start_time'], $p['end_time']])->all());

        $sessions = app(ActiveExamSessions::class)->elsewhere('here', [ActiveExamSessions::personKey(Teacher::class, 't')], '2026-12-01', '2026-12-20');
        $this->assertSame('another institution', $sessions->sole()['source']);
        foreach (['c-secret', 'Secret', 'their-colleague', 'their-exam'] as $private) {
            $this->assertStringNotContainsString($private, $sessions->toJson());
        }
        $this->assertCount(0, app(ActiveExamSessions::class)->elsewhere('here', [ActiveExamSessions::personKey(Teacher::class, 't')], '2026-12-08', '2026-12-20'));
    }
}
