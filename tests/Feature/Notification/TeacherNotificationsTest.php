<?php

namespace Tests\Feature\Notification;

use App\Events\Actions\AdminActionEvent;
use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\Courses;
use App\Models\SchoolEvent\SchoolEvent;
use App\Models\SchoolSemester;
use App\Models\Teacher;
use App\Notifications\ActivationCode\Teacher\TeacherSubscribedNotification;
use App\Services\Course\CourseService;
use App\Services\Course\TeacherCoursePreferenceService;
use App\Services\JointCourse\JointCourseTimetableService;
use App\Services\Notification\TeacherNotifier;
use App\Services\Teacher\TeacherBranchService;
use App\Services\Teacher\TeacherService;
use App\Services\Teacher\TeacherSpecialtyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/**
 * What teachers are told when something concerns them: the message reads
 * well, reaches the right teachers only, in the app and as a push, and only
 * once the change is committed.
 *
 * tea-1 (Ada) works in branch-1 only, tea-2 in branch-1 and branch-2.
 */
class TeacherNotificationsTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers;

    private object $school;
    private object $admin;
    private TeacherNotifier $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-01 08:00:00');
        Event::fake([AdminActionEvent::class]);
        $this->seedNotificationUsers();
        $this->ensureTeachers(['tea-2', 'tea-3']);
        $this->addTeacherToBranch('tea-2', 'branch-2');
        $this->school = (object) ['id' => 'branch-1'];
        $this->admin = (object) ['id' => 'adm-1'];
        $this->notifier = app(TeacherNotifier::class);

        DB::table('levels')->insert(['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't']);
        DB::table('system_academic_years')->insert(['id' => 'sys-1', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('semesters')->insert(['id' => 'first', 'name' => 'First Semester', 'count' => 1, 'program_name' => 's1']);
        DB::table('exam_types')->insert(['id' => 'ca', 'exam_name' => 'First Semester CA', 'semester' => 'first', 'type' => 'ca', 'program_name' => 'c1', 'semester_id' => 'first']);
        foreach (['swe' => 'Software Engineering', 'acc' => 'Accounting'] as $id => $name) {
            DB::table('specialties')->insert(['id' => $id, 'specialty_name' => $name, 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
            DB::table('school_academic_years')->insert(['id' => "sy-$id", 'specialty_id' => $id, 'system_academic_year_id' => 'sys-1', 'school_branch_id' => 'branch-1', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31']);
            DB::table('school_semesters')->insert(['id' => "ss-$id", 'semester_id' => 'first', 'school_year_id' => "sy-$id", 'school_branch_id' => 'branch-1', 'start_date' => '2026-10-05', 'end_date' => '2027-01-29', 'timetable_published' => false]);
        }
        foreach (['data' => ['SWE101', 'Data Structures'], 'net' => ['SWE103', 'Networks'], 'ledger' => ['ACC101', 'Ledgers']] as $id => [$code, $title]) {
            DB::table('courses')->insert(['id' => $id, 'course_code' => $code, 'course_title' => $title, 'credit' => 3, 'semester_id' => 'first', 'school_branch_id' => 'branch-1', 'status' => 'active']);
        }
        foreach (['data' => 'swe', 'net' => 'swe', 'ledger' => 'acc'] as $course => $specialty) {
            DB::table('course_specialties')->insert(['id' => "$course-$specialty", 'course_id' => $course, 'specialty_id' => $specialty, 'school_branch_id' => 'branch-1']);
        }
    }

    /** @return array<int, array> the data of a teacher's notifications, oldest first */
    private function inbox(string $teacherId = 'tea-1'): array
    {
        return DB::table('notifications')->where('notifiable_id', $teacherId)->orderBy('created_at')->pluck('data')
            ->map(fn ($data) => json_decode($data, true))->all();
    }

    private function onlyMessage(string $teacherId = 'tea-1'): array
    {
        $inbox = $this->inbox($teacherId);
        $this->assertCount(1, $inbox, json_encode($inbox));

        return $inbox[0];
    }

    private function assign(string $teacherId, string ...$courseIds): void
    {
        foreach ($courseIds as $courseId) {
            DB::table('teacher_course_preferences')->insert(['id' => Str::uuid(), 'teacher_id' => $teacherId, 'course_id' => $courseId, 'school_branch_id' => 'branch-1']);
        }
    }

    private function specialty(string $teacherId, string ...$specialtyIds): void
    {
        foreach ($specialtyIds as $specialtyId) {
            DB::table('teacher_specialty_preferences')->insert(['id' => Str::uuid(), 'teacher_id' => $teacherId, 'specialty_id' => $specialtyId, 'school_branch_id' => 'branch-1']);
        }
    }

    private function lesson(string $teacher, string $course, string $day, string $start, string $end, string $semester = 'ss-swe'): void
    {
        DB::table('timetable_versions')->insertOrIgnore(['id' => "v-$semester", 'version_number' => 1, 'label' => 'Version 1', 'scheduler_status' => 'optimal', 'school_branch_id' => 'branch-1', 'school_semester_id' => $semester]);
        DB::table('timetable_slots')->insert(['id' => Str::uuid(), 'version_id' => "v-$semester", 'school_branch_id' => 'branch-1', 'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end, 'break' => false, 'course_id' => $course, 'teacher_id' => $teacher, 'hall_id' => 'h']);
    }

    private function paper(string $course, string $date, ?string $invigilator = null): void
    {
        DB::table('exam_timetable_slots')->insert(['id' => "p-$course", 'date' => $date, 'start_time' => '08:00', 'end_time' => '10:00', 'exam_id' => 'exam-1', 'course_id' => $course, 'version_id' => 'v', 'school_branch_id' => 'branch-1']);
        if ($invigilator) {
            DB::table('exam_session_halls')->insert(['id' => "h-$course", 'exam_slot_id' => "p-$course", 'hall_id' => 'hall-1', 'specialty_id' => 'swe', 'candidate_count' => 40, 'school_branch_id' => 'branch-1']);
            DB::table('exam_invigilators')->insertOrIgnore(['id' => "inv-$invigilator", 'exam_id' => 'exam-1', 'actorable_id' => $invigilator, 'actorable_type' => (new Teacher())->getMorphClass(), 'school_branch_id' => 'branch-1']);
            DB::table('exam_session_invigs')->insert(['id' => "si-$course", 'exam_slot_id' => "p-$course", 'exam_session_hall_id' => "h-$course", 'invigilator_id' => "inv-$invigilator", 'school_branch_id' => 'branch-1']);
        }
    }

    // ------------------------------------------------------------ courses

    public function test_assigned_courses_reach_the_teacher_in_the_app_and_as_a_push(): void
    {
        $this->specialty('tea-1', 'swe');
        $this->device(Teacher::inBranch('branch-1')->find('tea-1'), 'token-ada');

        app(TeacherCoursePreferenceService::class)->assignTeacherCoursePreference($this->school, ['teacher_id' => 'tea-1', 'courseIds' => [['course_id' => 'data'], ['course_id' => 'net']]], $this->admin);

        $data = $this->onlyMessage();
        $this->assertSame('course_assigned', $data['type']);
        $this->assertSame('2 new courses assigned to you', $data['title']);
        $this->assertSame('You now teach **Data Structures (SWE101)** and **Networks (SWE103)**.', $data['body']);
        $this->assertSame(['/Course', 'branch-1'], [$data['route'], $data['school_branch_id']]);
        $this->assertSame([], $this->inbox('tea-2'));

        $this->assertSame(['token-ada'], $this->push->tokens());
        $message = $this->push->sent[0]['message'];
        $this->assertSame('You now teach Data Structures (SWE101) and Networks (SWE103).', $message->body);
        $this->assertSame(['course_assigned', 'teaching', '/Course'], [$message->data['type'], $message->data['category'], $message->data['route']]);
    }

    public function test_a_removed_course_is_told_to_the_teacher_who_had_it(): void
    {
        $this->assign('tea-1', 'data', 'net');

        app(TeacherCoursePreferenceService::class)->removeTeacherAssignedCourses($this->school, ['teacher_id' => 'tea-1', 'courseIds' => [['course_id' => 'net']]], $this->admin);

        $data = $this->onlyMessage();
        $this->assertSame(['course_removed', 'A course was removed from you', 'You no longer teach **Networks (SWE103)**.'], [$data['type'], $data['title'], $data['body']]);
    }

    public function test_changing_a_courses_teacher_tells_the_old_and_the_new_one(): void
    {
        $this->assign('tea-1', 'data');
        $this->specialty('tea-3', 'swe');

        app(TeacherCoursePreferenceService::class)->changeTeacherForCourse($this->school, ['course_id' => 'data', 'new_teacher_id' => 'tea-3']);

        $this->assertSame('course_removed', $this->onlyMessage('tea-1')['type']);
        $this->assertSame('course_assigned', $this->onlyMessage('tea-3')['type']);
    }

    public function test_nothing_is_sent_for_a_change_that_rolls_back(): void
    {
        try {
            DB::transaction(function () {
                $this->notifier->coursesAssigned('tea-1', 'branch-1', ['data']);
                throw new \RuntimeException('stop');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->inbox());
    }

    public function test_a_problem_while_notifying_never_breaks_the_change(): void
    {
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('down'));

        $this->notifier->coursesAssigned('tea-1', 'branch-1', ['data']);

        $this->assertSame([], $this->inbox());
    }

    public function test_teachers_of_several_branches_are_told_which_one_and_former_ones_nothing(): void
    {
        DB::table('teacher_school_branches')->where('teacher_id', 'tea-3')->update(['left_at' => now()]);

        foreach (['tea-1', 'tea-2', 'tea-3'] as $teacher) {
            $this->notifier->coursesAssigned($teacher, 'branch-1', ['data']);
        }

        $this->assertSame('You now teach **Data Structures (SWE101)**.', $this->onlyMessage('tea-1')['body']);
        $this->assertSame('You now teach **Data Structures (SWE101)**. (Main)', $this->onlyMessage('tea-2')['body']);
        $this->assertSame([], $this->inbox('tea-3'));
    }

    public function test_a_deactivated_course_is_told_to_its_teachers_once(): void
    {
        $this->assign('tea-1', 'data');

        app(CourseService::class)->bulkDeactivateCourse([['course_id' => 'data']], $this->school, $this->admin);
        app(CourseService::class)->bulkDeactivateCourse([['course_id' => 'data']], $this->school, $this->admin);

        $this->assertSame('course_deactivated', $this->onlyMessage()['type']);
        app(CourseService::class)->activateCourse($this->school, 'data', $this->admin);
        $this->assertSame('course_activated', $this->inbox()[1]['type']);
    }

    // -------------------------------------------------------- specialties

    public function test_only_teachers_newly_added_to_or_really_removed_from_a_specialty_are_told(): void
    {
        $this->specialty('tea-1', 'swe');
        $service = app(TeacherSpecialtyService::class);
        $both = ['specialty_id' => 'swe', 'teacher_ids' => ['tea-1', 'tea-3']];

        $service->assignTeachers($this->school, $both);
        $this->assertSame([], $this->inbox('tea-1'));
        $this->assertSame('You can now teach in **Software Engineering, Level 100**.', $this->onlyMessage('tea-3')['body']);

        DB::table('notifications')->delete();
        DB::table('teacher_specialty_preferences')->where('teacher_id', 'tea-1')->delete();
        $service->removeTeachers($this->school, $both);
        $this->assertSame([], $this->inbox('tea-1'));
        $this->assertSame('specialty_removed', $this->onlyMessage('tea-3')['type']);
    }

    public function test_specialty_preferences_name_every_specialty_and_teacher(): void
    {
        Mail::fake();
        app(TeacherService::class)->addSpecailtyPreference([
            ['teacher_id' => 'tea-1', 'specialty_id' => 'swe'],
            ['teacher_id' => 'tea-1', 'specialty_id' => 'acc'],
            ['teacher_id' => 'tea-3', 'specialty_id' => 'acc'],
        ], $this->school);

        $this->assertSame('You can now teach in **Accounting, Level 100** and **Software Engineering, Level 100**.', $this->onlyMessage()['body']);
        $this->assertSame('You can now teach in **Accounting, Level 100**.', $this->onlyMessage('tea-3')['body']);
    }

    // ------------------------------------------------------------ lessons

    public function test_a_published_timetable_reaches_its_teachers_and_a_new_version_only_those_it_changes(): void
    {
        $this->lesson('tea-1', 'data', 'monday', '08:00', '10:00');
        $this->lesson('tea-1', 'data', 'tuesday', '08:00', '10:00');
        $this->lesson('tea-3', 'net', 'monday', '10:00', '12:00');
        $this->notifier->lessonsPublished('ss-swe', [], updated: false);

        $data = $this->onlyMessage();
        $this->assertSame(['timetable_available', '/Schedule', 'ss-swe'], [$data['type'], $data['route'], $data['school_semester_id']]);
        $this->assertSame('You have **2 lessons** a week with Software Engineering, Level 100 in the **First Semester**, starting **5 Oct 2026**.', $data['body']);
        $this->assertStringContainsString('**1 lesson** a week', $this->onlyMessage('tea-3')['body']);
        $this->assertSame([], $this->inbox('tea-2'));

        // The same lessons again, but tea-1 loses all of theirs to tea-2.
        DB::table('notifications')->delete();
        $before = $this->notifier->lessonsNow('ss-swe');
        DB::table('timetable_slots')->where('teacher_id', 'tea-1')->update(['teacher_id' => 'tea-2']);
        $this->notifier->lessonsPublished('ss-swe', $before, updated: true);

        $this->assertSame('You no longer have lessons with Software Engineering, Level 100 in the **First Semester**.', $this->onlyMessage()['body']);
        $this->assertSame('timetable_updated', $this->onlyMessage('tea-2')['type']);
        $this->assertSame([], $this->inbox('tea-3'), 'their lessons are the same');
    }

    public function test_a_removed_lesson_is_named(): void
    {
        $this->notifier->lessonRemoved('ss-swe', 'tea-1', 'data', 'monday', '08:00 – 10:00');

        $this->assertSame('You no longer teach **Data Structures (SWE101)** to Software Engineering, Level 100 on **Monday, 08:00 – 10:00**.', $this->onlyMessage()['body']);
    }

    public function test_new_times_of_a_joint_course_are_told_once_a_class_has_its_timetable(): void
    {
        $hall = (string) Str::uuid();
        DB::table('halls')->insert(['id' => $hall, 'name' => 'Amphi', 'capacity' => 300, 'school_branch_id' => 'branch-1']);
        DB::table('semester_joint_courses')->insert(['id' => 'jc', 'course_id' => 'net', 'semester_id' => 'first', 'school_year_id' => 'sys-1', 'school_branch_id' => 'branch-1']);
        foreach (['swe', 'acc'] as $class) {
            DB::table('semester_joint_course_refs')->insert(['id' => "jr-$class", 'semester_joint_course_id' => 'jc', 'school_semester_id' => "ss-$class", 'school_branch_id' => 'branch-1']);
        }
        $this->assign('tea-1', 'net');
        $save = fn (string $day) => app(JointCourseTimetableService::class)->saveSlots($this->school, 'jc', [['day' => $day, 'start_time' => '08:00', 'end_time' => '10:00', 'teacher_id' => 'tea-1', 'hall_id' => $hall]]);

        $save('monday');
        $this->assertSame([], $this->inbox(), 'still planning');

        DB::table('school_semesters')->where('id', 'ss-acc')->update(['timetable_published' => true]);
        $save('monday');
        $this->assertSame([], $this->inbox(), 'nothing changed');
        $save('friday');
        $this->assertSame('The lessons of **Networks (SWE103)** have changed. You now teach it on **Friday, 08:00 – 10:00**.', $this->onlyMessage()['body']);
    }

    // -------------------------------------------------------------- exams

    public function test_an_exam_timetable_says_what_the_teacher_has_to_do(): void
    {
        DB::table('exams')->insert(['id' => 'exam-1', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'ca', 'school_year_id' => 'sy-swe', 'max_score' => 30, 'start_date' => '2026-11-23', 'end_date' => '2026-11-27']);
        $this->assign('tea-1', 'data');
        $this->paper('data', '2026-11-23');
        $this->paper('net', '2026-11-24', 'tea-3');
        // Networks is not assigned to tea-2, but they give this class its lessons.
        $this->lesson('tea-2', 'net', 'monday', '08:00', '10:00');

        $this->notifier->papersPublished('exam-1', [], updated: false);

        $data = $this->onlyMessage();
        $this->assertSame(['exam_timetable_published', 'exam-1', '/exam/exam-timetable/exam-1'], [$data['type'], $data['exam_id'], $data['route']]);
        $this->assertSame('First Semester CA timetable is out', $data['title']);
        $this->assertSame('The timetable for the **First Semester CA** of Software Engineering, Level 100 is out. Your course **Data Structures (SWE101)** is written on **23 Nov 2026**.', $data['body']);
        $this->assertStringEndsWith('You invigilate **1 paper**, on **24 Nov 2026 at 08:00**.', $this->onlyMessage('tea-3')['body']);
        $this->assertStringContainsString('Your course **Networks (SWE103)**', $this->onlyMessage('tea-2')['body']);

        // Networks gets another invigilator: tea-3 has nothing left, tea-1 is not concerned.
        DB::table('notifications')->delete();
        $before = $this->notifier->papersNow('exam-1');
        DB::table('exam_invigilators')->where('id', 'inv-tea-3')->delete();
        $this->notifier->papersPublished('exam-1', $before, updated: true);

        $this->assertSame([], $this->inbox('tea-1'));
        $this->assertSame([], $this->inbox('tea-2'));
        $data = $this->onlyMessage('tea-3');
        $this->assertStringStartsWith('You no longer have papers in the', $data['body']);
        $this->assertSame('/Exam', $data['route']);
    }

    // ---------------------------------------------------------- semesters

    public function test_a_new_semester_asks_for_preferred_times_only_when_the_school_uses_them(): void
    {
        Mail::fake();
        $semester = SchoolSemester::find('ss-swe');

        $this->notifier->semesterOpened($semester, ['tea-1'], askForTimes: true);
        $this->notifier->semesterOpened($semester, ['tea-3'], askForTimes: false);

        $data = $this->onlyMessage();
        $this->assertSame(['availability_request', '/preferred-times/ss-swe', 'ss-swe'], [$data['type'], $data['route'], $data['school_semester_id']]);
        $this->assertStringContainsString('from **5 Oct 2026** to **29 Jan 2027**', $data['body']);
        $data = $this->onlyMessage('tea-3');
        $this->assertSame(['new_semester_available', '/Semester'], [$data['type'], $data['route']]);
    }

    public function test_new_dates_of_a_semester_reach_the_teachers_of_the_class(): void
    {
        $this->specialty('tea-1', 'swe');
        $this->lesson('tea-3', 'net', 'monday', '08:00', '10:00');
        $semester = SchoolSemester::find('ss-swe');
        $semester->update(['end_date' => '2027-02-12']);

        $this->notifier->semesterDatesChanged($semester);

        $expected = 'The **First Semester** of Software Engineering, Level 100 now runs from **5 Oct 2026** to **12 Feb 2027**.';
        $this->assertSame([$expected, $expected], [$this->onlyMessage()['body'], $this->onlyMessage('tea-3')['body']]);
        $this->assertSame([], $this->inbox('tea-2'));
    }

    // ----------------------------------------------- place in the school

    public function test_deactivating_and_activating_a_teacher_is_told_once_each(): void
    {
        $service = app(TeacherBranchService::class);

        $service->setStatus($this->school, 'tea-1', 'inactive');
        $service->setStatus($this->school, 'tea-1', 'inactive');
        $this->assertSame(['account_deactivated', 'Your account at Main was deactivated'], [$this->onlyMessage()['type'], $this->onlyMessage()['title']]);

        $this->travel(1)->minutes();
        $service->setStatus($this->school, 'tea-1', 'active');
        $this->assertSame('account_activated', $this->inbox()[1]['type']);
    }

    public function test_leaving_a_branch_is_told_even_though_the_teacher_is_gone(): void
    {
        app(TeacherBranchService::class)->remove($this->school, 'tea-2');

        $data = $this->onlyMessage('tea-2');
        $this->assertSame(['branch_left', 'You were removed from Main', '/setting'], [$data['type'], $data['title'], $data['route']]);
    }

    public function test_a_transfer_names_both_branches(): void
    {
        $this->notifier->transferred('tea-1', 'branch-1', 'branch-2');

        $this->assertSame('You moved from **Main** to **Annex**.', $this->onlyMessage()['body']);
    }

    public function test_a_subscription_has_a_type_the_app_knows(): void
    {
        Mail::fake();
        Teacher::find('tea-1')->notify(new TeacherSubscribedNotification(now()->addYear()));

        $this->assertSame('subscription_activated', $this->onlyMessage()['type']);
    }

    // ------------------------------------------ announcements and events

    public function test_announcements_and_events_reach_their_teachers_once_when_due(): void
    {
        $morph = (new Teacher())->getMorphClass();
        DB::table('announcements')->insert(['id' => 'ann-1', 'title' => 'Staff meeting', 'status' => 'active', 'published_at' => now()->subMinute(), 'content' => '<p>Friday at <b>noon</b>.</p>', 'school_branch_id' => 'branch-1', 'label_id' => 'l']);
        DB::table('announcement_recipients')->insert(['id' => 'r-1', 'announcement_id' => 'ann-1', 'recipient_id' => 'tea-1', 'recipient_type' => $morph, 'school_branch_id' => 'branch-1']);

        $this->artisan('notifications:send-due')->assertSuccessful();
        $this->artisan('notifications:send-due')->assertSuccessful();

        $data = $this->onlyMessage();
        $this->assertSame(['announcement', 'Staff meeting', 'Friday at noon.', 'ann-1'], [$data['type'], $data['title'], $data['body'], $data['announcement_id']]);
        $this->assertSame([], $this->inbox('tea-3'));
    }

    public function test_an_event_invites_its_teachers_and_says_when_it_is_cancelled(): void
    {
        $event = (new SchoolEvent())->forceFill(['id' => 'ev-1', 'title' => 'Open Day', 'start_date' => '2026-10-20 09:00:00', 'end_date' => '2026-10-20 15:00:00', 'location' => 'the main hall', 'school_branch_id' => 'branch-1']);
        DB::table('event_invitee')->insert(['id' => 'i-1', 'event_id' => 'ev-1', 'actorable_id' => 'tea-1', 'actorable_type' => (new Teacher())->getMorphClass(), 'school_branch_id' => 'branch-1']);

        $this->notifier->schoolEventCancelled($event);
        $this->assertSame([], $this->inbox(), 'never announced, so nothing to cancel');

        $this->notifier->schoolEventPublished($event);
        $this->assertSame(['school_events', "You're invited: Open Day", 'ev-1'], [$this->inbox()[0]['type'], $this->inbox()[0]['title'], $this->inbox()[0]['event_id']]);

        $this->travel(1)->minutes();
        $event->notification_sent_at = now();
        $this->notifier->schoolEventCancelled($event);
        $this->assertSame('**Open Day** on **20 Oct 2026** was cancelled.', $this->inbox()[1]['body']);
    }

    // --------------------------------------------------------------- push

    public function test_every_type_has_a_push_category(): void
    {
        preg_match_all("/'((?:course_|specialty_|timetable|availability|new_semester|semester_|branch_|account_|announcement|school_event)[a-z_]*)'/", file_get_contents(app_path('Services/Notification/TeacherNotifier.php')), $m);
        $types = array_diff(array_unique($m[1]), ['course_title', 'course_id', 'specialty_name', 'timetable_published', 'announcement_id', 'specialty_id']);
        $types = [...$types, 'exam_timetable_published', 'exam_timetable_updated', 'resit_timetable_published', 'resit_timetable_updated'];

        $this->assertGreaterThan(20, count($types));
        foreach ($types as $type) {
            $this->assertArrayHasKey($type, config('push.types'), "config/push.php does not map '{$type}'");
        }
    }
}
