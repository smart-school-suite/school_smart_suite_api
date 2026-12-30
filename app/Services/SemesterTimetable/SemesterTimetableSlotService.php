<?php

namespace App\Services\SemesterTimetable;

use App\Exceptions\AppException;
use App\Jobs\SemesterTimetable\PushSemesterTimetableUpdated;
use App\Models\SemesterTimetable\SemesterTimetable;
use App\Models\SemesterTimetable\SemesterTimetableSlot;
use App\Models\SemesterTimetable\SemesterTimetableVersion;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Solution\Support\Time;
use App\Services\Notification\TeacherNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Edits one lesson of a generated semester timetable version.
 *
 * Deleting a lesson leaves a free period in its place, so the day keeps its
 * shape. Joint course lessons are shared with other specialties and set on
 * the joint course timetable page, so they can't be deleted here; breaks and
 * free periods have nothing to delete. When the version is the active one
 * its lesson is removed from the published timetable too, and its students
 * get a push (one for several deletes in a row, see PushSemesterTimetableUpdated).
 * Its teacher is told which lesson was removed.
 */
class SemesterTimetableSlotService
{
    public function __construct(private SemesterTimetableService $timetables) {}

    public function deleteSlot(object $currentSchool, string $versionId, string $day, string $startTime): array
    {
        $version = SemesterTimetableVersion::where('school_branch_id', $currentSchool->id)->find($versionId);
        if (!$version) {
            throw new AppException("Timetable version {$versionId} not found.", 404, 'Timetable Version Not Found', "We couldn't find this timetable version. It may have been deleted.");
        }

        $timetable = SemesterTimetable::where('school_branch_id', $currentSchool->id)
            ->where('timetable_version_id', $versionId)
            ->orderBy('created_at', 'desc')
            ->first();
        $days = json_decode(json_encode($timetable?->timetable_slots ?? []), true) ?? [];
        $day = strtolower(trim($day));
        $start = Time::toMinutes($startTime);

        [$days, $slot] = $this->withoutLesson($days, $day, $start, $startTime);

        DB::transaction(function () use ($currentSchool, $version, $versionId, $day, $start, $slot, $timetable, $days) {
            // Only the active version has rows here; for any other this deletes nothing.
            $published = SemesterTimetableSlot::where('school_branch_id', $currentSchool->id)
                ->where('version_id', $versionId)
                ->where('day_of_week', $day)
                ->where('course_id', $slot['course_id'])
                ->get()
                ->filter(fn (SemesterTimetableSlot $row) => Time::toMinutes((string) $row->getRawOriginal('start_time')) === $start)
                ->each->delete();

            // The lesson was on the timetable students use: tell them by push.
            if ($published->isNotEmpty() && $version->school_semester_id) {
                PushSemesterTimetableUpdated::soon((string) $version->school_semester_id);
                foreach ($published->pluck('teacher_id')->filter()->unique() as $teacherId) {
                    app(TeacherNotifier::class)->lessonRemoved((string) $version->school_semester_id, $teacherId, $slot['course_id'], $day, "{$slot['start_time']} – {$slot['end_time']}");
                }
            }

            // Saved last: if it fails, the published lesson is restored by the rollback.
            $timetable->timetable_slots = $days;
            $timetable->save();
        });

        return [
            'deleted' => [
                'day' => $day,
                'start_time' => $slot['start_time'],
                'end_time' => $slot['end_time'],
                'course_name' => $slot['course_name'] ?? null,
            ],
            'slots' => $this->timetables->getTimetableSlots($versionId, $currentSchool),
        ];
    }

    /**
     * The days with the lesson starting at $start on $day turned into a free
     * period, and the lesson removed. Refuses joint course lessons, breaks
     * and free periods.
     */
    public function withoutLesson(array $days, string $day, ?int $start, string $startTime = ''): array
    {
        [$dayIndex, $slotIndex] = $this->find($days, $day, $start);
        if ($dayIndex === null) {
            throw new AppException("No lesson on {$day} at {$startTime}.", 404, 'Lesson Not Found', 'This lesson is no longer on the timetable. Refresh the page to see the latest version.');
        }

        $slot = $days[$dayIndex]['slots'][$slotIndex];
        $type = $slot['slot_type'] ?? GridSlotDTO::TYPE_REGULAR;
        if ($type === GridSlotDTO::TYPE_JOINT) {
            throw new AppException('Joint course lessons cannot be deleted from a specialty timetable.', 422, 'Joint Course Lesson', 'This lesson is shared with other specialties. Change it on the joint course timetable page.');
        }
        if ($type !== GridSlotDTO::TYPE_REGULAR || empty($slot['course_id'])) {
            throw new AppException('Only lessons can be deleted.', 422, 'Nothing To Delete', 'Breaks and free periods are not lessons, so there is nothing to delete.');
        }

        // A free period in its place: same times, no course, teacher or hall.
        $days[$dayIndex]['slots'][$slotIndex] = [
            'start_time' => $slot['start_time'],
            'end_time' => $slot['end_time'],
            'teacher_id' => null,
            'teacher_name' => null,
            'teacher_picture' => null,
            'course_id' => null,
            'course_name' => null,
            'course_credit' => null,
            'course_type' => null,
            'hall_name' => null,
            'hall_capacity' => null,
            'hall_type' => null,
            'hall_location' => null,
            'hall_id' => null,
            'slot_type' => GridSlotDTO::TYPE_FREE,
        ];

        return [$days, $slot];
    }

    /** [day index, slot index] of the slot starting at $start on $day, or [null, null]. */
    private function find(array $days, string $day, ?int $start): array
    {
        if ($start === null) {
            return [null, null];
        }
        foreach ($days as $d => $entry) {
            if (strtolower((string) ($entry['day'] ?? '')) !== $day) {
                continue;
            }
            foreach ($entry['slots'] ?? [] as $s => $slot) {
                if (Time::toMinutes((string) ($slot['start_time'] ?? '')) === $start) {
                    return [$d, $s];
                }
            }
        }

        return [null, null];
    }
}
