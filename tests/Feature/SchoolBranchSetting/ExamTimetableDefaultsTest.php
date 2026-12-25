<?php

namespace Tests\Feature\SchoolBranchSetting;

use App\Exceptions\AppException;
use App\Models\SchoolBranchSetting;
use App\SchoolBranchSetting\Handlers\ExamTimetable\ExamDayHoursHandler;
use App\SchoolBranchSetting\Handlers\ExamTimetable\ExamSessionDurationHandler;
use App\SchoolBranchSetting\Registry\SettingUpdateRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExamTimetableDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private object $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (object) ['id' => 'branch-1'];
        DB::table('school_branches')->insert(['id' => 'branch-1', 'name' => 'Main', 'abbreviation' => 'M', 'school_id' => 'school-1']);
        DB::table('setting_categories')->insert(['id' => 'cat', 'name' => 'Exam Timetable Settings', 'key' => 'setting.category.examTimetable']);
        foreach ([
            'examTimetable.session_duration' => ['integer', 120],
            'examTimetable.day_start' => ['string', '08:00'],
            'examTimetable.day_end' => ['string', '17:00'],
        ] as $key => [$type, $value]) {
            DB::table('setting_definations')->insert(['id' => "def-$key", 'name' => $key, 'key' => $key, 'data_type' => $type, 'setting_category_id' => 'cat']);
            SchoolBranchSetting::create(['school_branch_id' => 'branch-1', 'setting_defination_id' => "def-$key", 'value' => $value]);
        }
    }

    private function setting(string $key): SchoolBranchSetting
    {
        return SchoolBranchSetting::with('settingDefination')->where('setting_defination_id', "def-$key")->first();
    }

    private function assertRejected(callable $call, string $why): void
    {
        try {
            $call();
            $this->fail($why);
        } catch (AppException $e) {
            $this->assertSame(400, $e->getCode());
        }
    }

    public function test_every_exam_timetable_default_has_a_handler(): void
    {
        $handlers = app(SettingUpdateRegistry::class)->handlers();
        foreach (['examTimetable.session_duration', 'examTimetable.day_start', 'examTimetable.day_end'] as $key) {
            $this->assertArrayHasKey($key, $handlers);
        }
    }

    public function test_the_exam_length_is_30_to_480_minutes_in_steps_of_15(): void
    {
        $handler = new ExamSessionDurationHandler();

        $this->assertSame(60, (int) $handler->handle($this->setting('examTimetable.session_duration'), '60', $this->school, null)->value);
        foreach ([15, 125, 500, 'one hour'] as $value) {
            $this->assertRejected(fn() => $handler->handle($this->setting('examTimetable.session_duration'), $value, $this->school, null), "Expected $value minutes to be rejected.");
        }
        $this->assertSame(60, (int) $this->setting('examTimetable.session_duration')->value);
    }

    public function test_the_exam_day_starts_before_it_ends_and_holds_one_exam(): void
    {
        $hours = new ExamDayHoursHandler();

        $this->assertSame('15:00', $hours->handle($this->setting('examTimetable.day_end'), '15:00', $this->school, null)->value);
        $this->assertRejected(fn() => $hours->handle($this->setting('examTimetable.day_start'), '16:00', $this->school, null), 'Start after end.');
        $this->assertRejected(fn() => $hours->handle($this->setting('examTimetable.day_start'), '8am', $this->school, null), 'Not HH:MM.');
        // 14:00 to 15:00 can't hold a 120-minute exam.
        $this->assertRejected(fn() => $hours->handle($this->setting('examTimetable.day_start'), '14:00', $this->school, null), 'Day shorter than an exam.');
        // Nor can the exam outgrow the day: 08:00 to 15:00 is 7 hours.
        $this->assertRejected(fn() => (new ExamSessionDurationHandler())->handle($this->setting('examTimetable.session_duration'), 480, $this->school, null), 'Exam longer than the day.');
        $this->assertSame('08:00', $this->setting('examTimetable.day_start')->value);
    }
}
