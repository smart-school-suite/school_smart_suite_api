<?php

namespace Tests\Feature\ExamTimetable;

use App\Exceptions\AppException;
use App\Models\ExamTimetable\ExamTimetableVersion;
use App\Models\ResitTimetable\ResitTimetableVersion;
use App\Services\ExamTimetable\ExamTimetableVersionService;
use App\Services\ResitTimetable\ResitTimetableVersionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Exam and resit timetable versions keep their own constraint settings, can
 * start with an earlier version's, and can be deleted unless in use.
 */
class TimetableVersionSettingsTest extends TestCase
{
    use RefreshDatabase;

    private object $school;
    private ExamTimetableVersionService $exams;
    private ResitTimetableVersionService $resits;

    private const SETTINGS = [
        'constraints' => ['session_duration' => ['duration' => 90], 'course_requested_slot' => [['course_id' => 'algo']]],
        'configured' => ['session_duration', 'course_requested_slot'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (object) ['id' => 'b'];
        $this->exams = app(ExamTimetableVersionService::class);
        $this->resits = app(ResitTimetableVersionService::class);

        DB::table('exam_types')->insert(['id' => 'et', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'HND', 'semester_id' => 'sem-1']);
        foreach (['exam', 'other'] as $id) {
            DB::table('exams')->insert(['id' => $id, 'school_branch_id' => 'b', 'exam_type_id' => 'et', 'school_year_id' => 'sy', 'start_date' => '2099-12-01', 'end_date' => '2099-12-05']);
        }
        DB::table('resit_exams')->insert(['id' => 'resit', 'school_branch_id' => 'b', 'exam_type_id' => 'et', 'school_year_id' => 'sy', 'start_date' => '2099-12-07', 'end_date' => '2099-12-08']);
    }

    public function test_an_exam_version_keeps_its_settings_and_a_new_one_can_copy_them(): void
    {
        $first = $this->exams->createVersion($this->school, ['exam_id' => 'exam']);
        $this->assertNull($first->fresh()->settings);

        $saved = $this->exams->saveSettings($this->school, $first->id, self::SETTINGS);
        $this->assertSame(self::SETTINGS['configured'], $saved['configured_constraints']);
        $this->assertFalse($saved['settings_changed']);

        $copy = $this->exams->createVersion($this->school, ['exam_id' => 'exam', 'copy_from_version_id' => $first->id]);
        $this->assertSame('Version 2', $copy->label);
        $this->assertEquals(self::SETTINGS, $copy->fresh()->settings);

        $empty = $this->exams->createVersion($this->school, ['exam_id' => 'exam']);
        $this->assertNull($empty->fresh()->settings);

        $listed = collect($this->exams->getVersionExamId($this->school, 'exam'))->keyBy('id');
        $this->assertSame(self::SETTINGS['configured'], $listed[$copy->id]['configured_constraints']);
        $this->assertSame([], $listed[$empty->id]['configured_constraints']);
        $this->assertFalse($listed[$first->id]['is_active']);
    }

    public function test_settings_are_not_copied_from_another_exams_version(): void
    {
        $other = $this->exams->createVersion($this->school, ['exam_id' => 'other']);

        $this->expectException(AppException::class);
        $this->exams->createVersion($this->school, ['exam_id' => 'exam', 'copy_from_version_id' => $other->id]);
    }

    public function test_settings_edited_after_generation_are_marked_changed(): void
    {
        $version = $this->exams->createVersion($this->school, ['exam_id' => 'exam']);
        $version->update(['settings' => self::SETTINGS, 'generated_settings' => self::SETTINGS]);
        $this->assertFalse($this->exams->getSettings($this->school, $version->id)['settings_changed']);

        $edited = self::SETTINGS;
        $edited['constraints']['session_duration']['duration'] = 120;
        $this->assertTrue($this->exams->saveSettings($this->school, $version->id, $edited)['settings_changed']);
    }

    public function test_a_generating_or_active_exam_version_is_not_deleted(): void
    {
        $generating = $this->exams->createVersion($this->school, ['exam_id' => 'exam']);
        $generating->update(['scheduler_status' => ExamTimetableVersion::STATUS_GENERATING]);
        try {
            $this->exams->deleteVersion($this->school, $generating->id);
            $this->fail('A generating version was deleted.');
        } catch (AppException) {
            $this->assertNotNull($generating->fresh());
        }

        $idle = $this->exams->createVersion($this->school, ['exam_id' => 'exam']);
        $this->exams->deleteVersion($this->school, $idle->id);
        $this->assertNull($idle->fresh());
    }

    public function test_a_resit_version_keeps_and_copies_its_settings_and_can_be_deleted(): void
    {
        $first = $this->resits->createVersion($this->school, ['resit_exam_id' => 'resit']);
        $this->resits->saveSettings($this->school, $first->id, self::SETTINGS);

        $copy = $this->resits->createVersion($this->school, ['resit_exam_id' => 'resit', 'copy_from_version_id' => $first->id]);
        $this->assertEquals(self::SETTINGS, $copy->fresh()->settings);
        $this->assertSame(self::SETTINGS['configured'], $this->resits->versionsFor($this->school, 'resit')->firstWhere('id', $copy->id)['configured_constraints']);

        $copy->update(['scheduler_status' => ResitTimetableVersion::STATUS_GENERATING]);
        try {
            $this->resits->deleteVersion($this->school, $copy->id);
            $this->fail('A generating version was deleted.');
        } catch (AppException) {
        }

        $this->resits->deleteVersion($this->school, $first->id);
        $this->assertNull($first->fresh());
    }
}
