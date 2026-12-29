<?php

namespace App\Services\Notification;

use App\Models\Announcement;
use App\Models\Announcement\AnnouncementRecipient;
use App\Models\Course\SemesterJointCourse;
use App\Models\Courses;
use App\Models\Exam\Exam;
use App\Models\ResitExam;
use App\Models\Schoolbranches;
use App\Models\SchoolEvent\SchoolEvent;
use App\Models\SchoolEvent\SchoolEventInvitee;
use App\Models\SchoolSemester;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\Teacher\TeacherSchoolBranch;
use App\Models\Teacher\TeacherSpecialty;
use App\Models\TeacherCoursePreference;
use App\Notifications\Student\Formats;
use App\Notifications\Teacher\TeacherNotification;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The one place that tells teachers about what happens to them: courses and
 * specialties given or taken away, their lessons, exam duties, semesters,
 * their place in a school branch, announcements and events.
 *
 * Like StudentNotifier: call it inside or after the transaction that made
 * the change (nothing is sent for a change that rolls back), and it never
 * throws (a notification that cannot be built is logged).
 *
 * When a timetable is replaced, only teachers whose own part in it changed
 * are told. Take lessonsNow() or papersNow() before the change and pass it in.
 */
class TeacherNotifier
{
    // Screens of the teacher app.
    private const COURSES = '/Course';
    private const SCHEDULE = '/Schedule';
    private const SEMESTERS = '/Semester';
    private const EXAMS = '/Exam';
    private const SETTINGS = '/setting';
    private const NOTIFICATIONS = '/notification/Notification';

    public function __construct(private TeacherDuties $duties) {}

    // ------------------------------------------------ courses, specialties

    /** @param iterable<string> $courseIds */
    public function coursesAssigned(string $teacherId, string $branchId, iterable $courseIds): void
    {
        $this->guard(__FUNCTION__, function () use ($teacherId, $branchId, $courseIds) {
            $courses = $this->courses($courseIds);
            if ($courses->isEmpty()) {
                return;
            }
            $this->send($teacherId, $branchId, new TeacherNotification(
                'course_assigned',
                $courses->count() === 1 ? 'New course assigned to you' : "{$courses->count()} new courses assigned to you",
                "You now teach {$this->list($courses->values()->all())}.",
                ['course_id' => $courses->count() === 1 ? $courses->keys()->first() : null],
                self::COURSES,
            ));
        });
    }

    /** @param iterable<string> $courseIds */
    public function coursesRemoved(string $teacherId, string $branchId, iterable $courseIds): void
    {
        $this->guard(__FUNCTION__, function () use ($teacherId, $branchId, $courseIds) {
            $courses = $this->courses($courseIds);
            if ($courses->isEmpty()) {
                return;
            }
            $this->send($teacherId, $branchId, new TeacherNotification(
                'course_removed',
                $courses->count() === 1 ? 'A course was removed from you' : "{$courses->count()} courses were removed from you",
                "You no longer teach {$this->list($courses->values()->all())}.",
                route: self::COURSES,
            ));
        });
    }

    /** The course's teachers, when it is deactivated or activated again. */
    public function courseStatusChanged(Courses $course): void
    {
        $this->guard(__FUNCTION__, function () use ($course) {
            $active = $course->status === 'active';
            $name = $this->courseName($course);
            $this->send(
                TeacherCoursePreference::where('school_branch_id', $course->school_branch_id)->where('course_id', $course->id)->pluck('teacher_id'),
                $course->school_branch_id,
                new TeacherNotification(
                    $active ? 'course_activated' : 'course_deactivated',
                    $active ? 'A course of yours is active again' : 'A course of yours was deactivated',
                    $active ? "**{$name}** is back among your courses." : "**{$name}** was deactivated and is no longer among your courses.",
                    ['course_id' => $course->id],
                    self::COURSES,
                ),
            );
        });
    }

    /** @param string|iterable<string> $teacherIds  @param string|iterable<string> $specialtyIds */
    public function specialtiesAssigned(string|iterable $teacherIds, string $branchId, string|iterable $specialtyIds, bool $email = false): void
    {
        $this->guard(__FUNCTION__, function () use ($teacherIds, $branchId, $specialtyIds, $email) {
            $names = $this->specialties($specialtyIds);
            if ($names === []) {
                return;
            }
            $this->send($teacherIds, $branchId, new TeacherNotification(
                'specialty_assigned',
                count($names) === 1 ? 'You were added to a specialty' : 'You were added to ' . count($names) . ' specialties',
                "You can now teach in {$this->list($names)}.",
                route: self::COURSES,
                email: $email,
            ));
        });
    }

    /** @param iterable<string> $teacherIds */
    public function specialtyRemoved(iterable $teacherIds, string $branchId, string $specialtyId): void
    {
        $this->guard(__FUNCTION__, function () use ($teacherIds, $branchId, $specialtyId) {
            $this->send($teacherIds, $branchId, new TeacherNotification(
                'specialty_removed',
                'You were removed from a specialty',
                "You are no longer among the teachers of {$this->list($this->specialties($specialtyId))}.",
                route: self::COURSES,
            ));
        });
    }

    // ------------------------------------------------------------- lessons

    /** Each teacher's lessons now, to compare after a change. Null when they can't be read. */
    public function lessonsNow(string $schoolSemesterId): ?array
    {
        return $this->guard(__FUNCTION__, fn () => $this->duties->lessons($schoolSemesterId));
    }

    /**
     * The semester's timetable was published, or replaced when there was one
     * before (even one without lessons of a teacher who has some now).
     */
    public function lessonsPublished(string $schoolSemesterId, ?array $before, bool $updated): void
    {
        $this->guard(__FUNCTION__, function () use ($schoolSemesterId, $before, $updated) {
            $semester = $this->semester($schoolSemesterId);
            if (! $semester || $before === null) {
                return;
            }
            $after = $this->duties->lessons($schoolSemesterId);
            $class = $this->className($semester->schoolYear?->specialty);
            $name = $this->semesterName($semester);
            $start = Carbon::parse($semester->start_date);

            // Teachers with the same number of lessons get the same words.
            $groups = collect($updated ? TeacherDuties::changed($before, $after) : array_keys($after))
                ->groupBy(fn ($teacherId) => count($after[$teacherId] ?? []));

            foreach ($groups as $count => $teacherIds) {
                $lessons = $count === 1 ? '**1 lesson** a week' : "**{$count} lessons** a week";
                [$title, $body] = match (true) {
                    ! $updated => ['Your class timetable is out', "You have {$lessons} with {$class} in the **{$name}**"
                        . ($start->isFuture() ? ", starting **{$start->format('j M Y')}**." : '.')],
                    $count === 0 => ['Your class timetable changed', "You no longer have lessons with {$class} in the **{$name}**."],
                    default => ['Your class timetable changed', "Your lessons with {$class} in the **{$name}** have changed. You now have {$lessons}."],
                };
                $this->send($teacherIds, $semester->school_branch_id, new TeacherNotification(
                    $updated ? 'timetable_updated' : 'timetable_available',
                    $title,
                    $body,
                    ['school_semester_id' => $semester->id],
                    self::SCHEDULE,
                ));
            }
        });
    }

    /** One lesson was taken off the published timetable. */
    public function lessonRemoved(string $schoolSemesterId, string $teacherId, string $courseId, string $day, string $time): void
    {
        $this->guard(__FUNCTION__, function () use ($schoolSemesterId, $teacherId, $courseId, $day, $time) {
            $semester = $this->semester($schoolSemesterId);
            $course = $this->courses([$courseId])->first();
            if (! $semester || ! $course) {
                return;
            }
            $this->send($teacherId, $semester->school_branch_id, new TeacherNotification(
                'timetable_updated',
                'A lesson was removed from your timetable',
                "You no longer teach **{$course}** to {$this->className($semester->schoolYear?->specialty)} on **" . ucfirst($day) . ", {$time}**.",
                ['school_semester_id' => $semester->id],
                self::SCHEDULE,
            ));
        });
    }

    /** The times of a joint course now, per teacher, to compare after a change. */
    public function jointLessonsNow(string $semesterJointCourseId): ?array
    {
        return $this->guard(__FUNCTION__, fn () => $this->duties->jointLessons($semesterJointCourseId));
    }

    /**
     * A joint course got other times. Teachers see them once a class that
     * takes it has a published timetable; before that it is still planning.
     */
    public function jointLessonsChanged(SemesterJointCourse $jointCourse, ?array $before): void
    {
        $this->guard(__FUNCTION__, function () use ($jointCourse, $before) {
            $published = SchoolSemester::whereIn('id', $jointCourse->semesterJointCourseRef()->pluck('school_semester_id'))
                ->where('timetable_published', true)
                ->exists();
            if (! $published || $before === null) {
                return;
            }
            $after = $this->duties->jointLessons($jointCourse->id);
            $course = $this->courses([$jointCourse->course_id])->first();
            $week = array_flip(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']);

            foreach (TeacherDuties::changed($before, $after) as $teacherId) {
                $times = collect($after[$teacherId] ?? [])
                    ->map(fn (string $lesson) => explode('|', $lesson))
                    ->sortBy(fn (array $lesson) => ($week[$lesson[0]] ?? 7) . $lesson[1])
                    ->map(fn (array $lesson) => ucfirst($lesson[0]) . ", {$lesson[1]} – {$lesson[2]}")
                    ->values()->all();
                $this->send((string) $teacherId, $jointCourse->school_branch_id, new TeacherNotification(
                    'timetable_updated',
                    'Your class timetable changed',
                    $times === []
                        ? "You no longer have lessons of **{$course}**."
                        : "The lessons of **{$course}** have changed. You now teach it on {$this->list($times)}.",
                    route: self::SCHEDULE,
                ));
            }
        });
    }

    // --------------------------------------------------------------- exams

    /** Each teacher's papers now, to compare after a change. Null when they can't be read. */
    public function papersNow(string $examId, bool $resit = false): ?array
    {
        return $this->guard(__FUNCTION__, fn () => $this->duties->papers($examId, $resit));
    }

    /** An exam or resit timetable was published or changed: for those who invigilate or whose courses are written. */
    public function papersPublished(string $examId, ?array $before, bool $updated, bool $resit = false): void
    {
        $this->guard(__FUNCTION__, function () use ($examId, $before, $updated, $resit) {
            $exam = ($resit ? ResitExam::query() : Exam::query())->with(['examType', 'schoolYear.specialty.level'])->find($examId);
            if (! $exam || $before === null) {
                return;
            }
            $after = $this->duties->papers($examId, $resit);
            $name = Formats::examName($exam->examType, $resit ? 'resit' : 'exam');
            $of = $exam->schoolYear?->specialty ? "**{$name}** of {$this->className($exam->schoolYear->specialty)}" : "**{$name}**";
            $kind = $resit ? 'resit_timetable' : 'exam_timetable';
            $titles = $this->courses(collect($after)->flatMap(fn (array $duties) => $duties['courses'])->map(fn (string $paper) => explode('|', $paper)[3])->unique());

            foreach ($updated ? TeacherDuties::changed($before, $after) : array_keys($after) as $teacherId) {
                $duties = $after[$teacherId] ?? null;
                $this->send((string) $teacherId, $exam->school_branch_id, new TeacherNotification(
                    $kind . ($updated ? '_updated' : '_published'),
                    $updated ? "{$name} timetable changed" : "{$name} timetable is out",
                    match (true) {
                        $duties === null => "You no longer have papers in the {$of}.",
                        $updated => "The timetable for the {$of} has changed. {$this->dutiesText($duties, $titles)}",
                        default => "The timetable for the {$of} is out. {$this->dutiesText($duties, $titles)}",
                    },
                    // Without papers the teacher can't open this exam any more.
                    $duties ? [$resit ? 'resit_exam_id' : 'exam_id' => $exam->id] : [],
                    $duties ? ($resit ? '/exam/resit-timetable/' : '/exam/exam-timetable/') . $exam->id : self::EXAMS,
                ));
            }
        });
    }

    /** "You invigilate **2 papers**, first on **23 Nov 2026 at 08:00**. Your course **X** is on **24 Nov 2026**." */
    private function dutiesText(array $duties, Collection $titles): string
    {
        $text = [];
        // Two halls of one paper are one paper.
        $invigilates = collect($duties['invigilates'])->map(fn (string $paper) => implode('|', array_slice(explode('|', $paper), 0, 4)))->unique()->values();
        if ($invigilates->isNotEmpty()) {
            [$date, $time] = explode('|', $invigilates[0]);
            $when = '**' . Formats::date($date) . " at {$time}**";
            $text[] = $invigilates->count() === 1
                ? "You invigilate **1 paper**, on {$when}."
                : "You invigilate **{$invigilates->count()} papers**, the first on {$when}.";
        }
        $courses = collect($duties['courses'])->map(fn (string $paper) => explode('|', $paper))->unique(fn (array $paper) => $paper[3])->values();
        if ($courses->count() === 1) {
            $text[] = 'Your course **' . ($titles[$courses[0][3]] ?? 'in it') . '** is written on **' . Formats::date($courses[0][0]) . '**.';
        } elseif ($courses->isNotEmpty()) {
            $text[] = "**{$courses->count()}** of your courses are written, from **" . Formats::date($courses[0][0]) . '**.';
        }

        return implode(' ', $text);
    }

    // ----------------------------------------------------------- semesters

    /**
     * A semester of a class was created. When the school plans its timetable
     * around preferred teaching times, its teachers are asked for theirs.
     */
    public function semesterOpened(SchoolSemester $semester, iterable $teacherIds, bool $askForTimes): void
    {
        $this->guard(__FUNCTION__, function () use ($semester, $teacherIds, $askForTimes) {
            $semester = $this->semester($semester->id);
            $class = $this->className($semester->schoolYear?->specialty);
            $name = $this->semesterName($semester);
            $dates = $this->period($semester);

            $this->send($teacherIds, $semester->school_branch_id, $askForTimes
                ? new TeacherNotification(
                    'availability_request',
                    'When do you prefer to teach?',
                    "The **{$name}** of {$class} runs {$dates}. Choose your preferred teaching times before the timetable is made.",
                    ['school_semester_id' => $semester->id],
                    "/preferred-times/{$semester->id}",
                    email: true,
                )
                : new TeacherNotification(
                    'new_semester_available',
                    'New semester',
                    "The **{$name}** of {$class} runs {$dates}. You will be told when the timetable is out.",
                    ['school_semester_id' => $semester->id],
                    self::SEMESTERS,
                ));
        });
    }

    /** The semester starts or ends on another day. */
    public function semesterDatesChanged(SchoolSemester $semester): void
    {
        $this->guard(__FUNCTION__, function () use ($semester) {
            $semester = $this->semester($semester->id);
            $teachers = TeacherSpecialty::where('school_branch_id', $semester->school_branch_id)
                ->where('specialty_id', $semester->schoolYear?->specialty_id)
                ->pluck('teacher_id')
                ->merge(array_keys($this->duties->lessons($semester->id)));

            $this->send($teachers, $semester->school_branch_id, new TeacherNotification(
                'semester_updated',
                'Semester dates changed',
                "The **{$this->semesterName($semester)}** of {$this->className($semester->schoolYear?->specialty)} now runs {$this->period($semester)}.",
                ['school_semester_id' => $semester->id],
                self::SEMESTERS,
            ));
        });
    }

    // ------------------------------------------------ place in the school

    public function joinedBranch(string $teacherId, string $branchId): void
    {
        $this->membership(__FUNCTION__, $teacherId, $branchId, 'branch_joined',
            fn (string $branch) => ["You were added to {$branch}", "You can now teach at **{$branch}**."]);
    }

    public function leftBranch(string $teacherId, string $branchId): void
    {
        $this->membership(__FUNCTION__, $teacherId, $branchId, 'branch_left',
            fn (string $branch) => ["You were removed from {$branch}", "You no longer teach at **{$branch}**. Contact the school if you think this is a mistake."]);
    }

    public function transferred(string $teacherId, string $fromBranchId, string $toBranchId): void
    {
        $this->guard(__FUNCTION__, fn () => $this->membership('transferred', $teacherId, $toBranchId, 'branch_transferred',
            fn (string $branch) => ["You were transferred to {$branch}", "You moved from **{$this->branchName($fromBranchId)}** to **{$branch}**."]));
    }

    public function branchStatusChanged(string $teacherId, string $branchId, bool $active): void
    {
        $this->membership(__FUNCTION__, $teacherId, $branchId, $active ? 'account_activated' : 'account_deactivated',
            fn (string $branch) => $active
                ? ["Your account at {$branch} is active again", "You can use the app for **{$branch}** again."]
                : ["Your account at {$branch} was deactivated", "You can't use the app for **{$branch}** any more. Contact the school if you think this is a mistake."]);
    }

    private function membership(string $what, string $teacherId, string $branchId, string $type, callable $text): void
    {
        $this->guard($what, function () use ($teacherId, $branchId, $type, $text) {
            // Whatever their status: they may just have left or been deactivated.
            $teacher = Teacher::find($teacherId);
            if (! $teacher) {
                return;
            }
            [$title, $body] = $text($this->branchName($branchId));
            $teacher->notify(new TeacherNotification($type, $title, $body, ['school_branch_id' => $branchId], self::SETTINGS));
        });
    }

    // --------------------------------------------- announcements and events

    public function announcementPublished(Announcement $announcement): void
    {
        $this->guard(__FUNCTION__, function () use ($announcement) {
            $this->send(
                AnnouncementRecipient::where('announcement_id', $announcement->id)
                    ->where('recipient_type', (new Teacher())->getMorphClass())
                    ->pluck('recipient_id'),
                $announcement->school_branch_id,
                new TeacherNotification(
                    'announcement',
                    trim((string) $announcement->title) ?: 'New announcement',
                    Formats::excerpt($announcement->content) ?: 'A new announcement has been posted.',
                    ['announcement_id' => $announcement->id],
                ),
            );
        });
    }

    public function schoolEventPublished(SchoolEvent $event): void
    {
        $this->guard(__FUNCTION__, function () use ($event) {
            $date = Formats::date($event->start_date);
            $place = trim((string) $event->location);
            $title = $this->eventTitle($event);
            $this->send($this->invitees($event), $event->school_branch_id, new TeacherNotification(
                'school_events',
                "You're invited: {$title}",
                "**{$title}** takes place" . ($date ? " on **{$date}**" : '') . ($place !== '' ? " at {$place}" : '') . '. Open the event for the details.',
                ['event_id' => $event->id],
            ));
        });
    }

    /** Call before the event (and its invitations) is deleted. Only for one they were told about and that is still ahead. */
    public function schoolEventCancelled(SchoolEvent $event): void
    {
        $this->guard(__FUNCTION__, function () use ($event) {
            $over = $event->end_date ?? $event->start_date;
            if (! $event->notification_sent_at || ($over && Carbon::parse($over)->isPast())) {
                return;
            }
            $date = Formats::date($event->start_date);
            $title = $this->eventTitle($event);
            $this->send($this->invitees($event), $event->school_branch_id, new TeacherNotification(
                'school_event_cancelled',
                "Cancelled: {$title}",
                "**{$title}**" . ($date ? " on **{$date}**" : '') . ' was cancelled.',
                route: self::NOTIFICATIONS,
            ));
        });
    }

    private function invitees(SchoolEvent $event): Collection
    {
        return SchoolEventInvitee::where('event_id', $event->id)
            ->where('actorable_type', (new Teacher())->getMorphClass())
            ->pluck('actorable_id');
    }

    private function eventTitle(SchoolEvent $event): string
    {
        return trim((string) $event->title) ?: 'School event';
    }

    // ------------------------------------------------------------- sending

    /**
     * Sends to the active teachers of a branch among these; others are left
     * out. Those who work in several branches are also told which one it is.
     */
    private function send(string|iterable $teacherIds, ?string $branchId, TeacherNotification $notification): void
    {
        $ids = collect(is_string($teacherIds) ? [$teacherIds] : $teacherIds)->filter()->map(fn ($id) => (string) $id)->unique();
        if (! $branchId || $ids->isEmpty()) {
            return;
        }
        $teachers = $ids->chunk(500)->flatMap(fn (Collection $chunk) => Teacher::inBranch($branchId, 'active')->whereIn('id', $chunk->values())->get());
        $elsewhere = TeacherSchoolBranch::current()->whereIn('teacher_id', $teachers->pluck('id'))->where('school_branch_id', '!=', $branchId)->pluck('teacher_id')->flip();

        foreach ($teachers->groupBy(fn (Teacher $teacher) => $elsewhere->has($teacher->id) ? 1 : 0) as $several => $group) {
            Notification::send($group, new TeacherNotification(
                $notification->type(),
                $notification->title(),
                $notification->body() . ($several ? " ({$this->branchName($branchId)})" : ''),
                [...$notification->ids(), 'school_branch_id' => $branchId],
                $notification->route(),
                $notification->emails(),
            ));
        }
    }

    // --------------------------------------------------------------- words

    /** @return Collection<string, string> course id => "Data Structures (SWE101)" */
    private function courses(iterable $courseIds): Collection
    {
        return Courses::whereIn('id', collect($courseIds)->unique()->values())->orderBy('course_title')->get()
            ->mapWithKeys(fn (Courses $course) => [$course->id => $this->courseName($course)]);
    }

    private function courseName(Courses $course): string
    {
        $code = trim((string) $course->course_code);

        return trim((string) $course->course_title) . ($code !== '' ? " ({$code})" : '');
    }

    /** @return array<int, string> "Software Engineering, Level 100" */
    private function specialties(string|iterable $specialtyIds): array
    {
        return Specialty::with('level')->whereIn('id', collect(is_string($specialtyIds) ? [$specialtyIds] : $specialtyIds)->unique()->values())
            ->orderBy('specialty_name')->get()
            ->map(fn (Specialty $specialty) => $this->className($specialty))
            ->all();
    }

    private function className(?Specialty $specialty): string
    {
        return $specialty ? implode(', ', array_filter([$specialty->specialty_name, $specialty->level?->name])) : 'your class';
    }

    private function branchName(string $branchId): string
    {
        return Schoolbranches::whereKey($branchId)->value('name') ?? 'your school';
    }

    private function semester(string $schoolSemesterId): ?SchoolSemester
    {
        return SchoolSemester::with(['semester', 'schoolYear.specialty.level'])->find($schoolSemesterId);
    }

    private function semesterName(SchoolSemester $semester): string
    {
        return $semester->semester?->name ?? 'semester';
    }

    private function period(SchoolSemester $semester): string
    {
        return 'from **' . Formats::date($semester->start_date) . '** to **' . Formats::date($semester->end_date) . '**';
    }

    /** "**A**, **B** and **C**"; a long list ends with "and 4 more". */
    private function list(array $names): string
    {
        $shown = array_map(fn (string $name) => "**{$name}**", array_slice($names, 0, count($names) > 5 ? 4 : 5));
        if (count($names) > count($shown)) {
            return implode(', ', $shown) . ' and ' . (count($names) - count($shown)) . ' more';
        }

        return collect($shown)->join(', ', ' and ');
    }

    /** Runs $work and returns its result; logs and swallows anything it throws. */
    private function guard(string $what, callable $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            Log::warning('Teacher notification not sent', [
                'notification' => $what,
                'error' => $e::class . ': ' . $e->getMessage(),
            ]);

            return null;
        }
    }
}
