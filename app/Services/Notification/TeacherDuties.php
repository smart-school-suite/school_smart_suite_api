<?php

namespace App\Services\Notification;

use App\Models\Course\JointCourseSlot;
use App\Models\Courses;
use App\Models\Teacher;
use App\Models\TeacherCoursePreference;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What each teacher has to do in one published timetable, as short strings
 * that can be compared. Taken before and after a timetable is replaced, it
 * tells which teachers the change concerns.
 */
class TeacherDuties
{
    /**
     * Lessons in the semester's published timetable.
     *
     * @return array<string, array<int, string>> teacher id => "day|start|end|course|hall"
     */
    public function lessons(string $schoolSemesterId): array
    {
        return DB::table('timetable_slots as slot')
            ->join('timetable_versions as version', 'version.id', '=', 'slot.version_id')
            ->where('version.school_semester_id', $schoolSemesterId)
            ->where('slot.break', false)
            ->whereNotNull('slot.course_id')
            ->whereNotNull('slot.teacher_id')
            ->get(['slot.teacher_id', 'slot.day_of_week', 'slot.start_time', 'slot.end_time', 'slot.course_id', 'slot.hall_id'])
            ->groupBy('teacher_id')
            ->map(fn (Collection $slots) => $this->sorted($slots->map(fn ($slot) => implode('|', [
                strtolower($slot->day_of_week), $this->clock($slot->start_time), $this->clock($slot->end_time), $slot->course_id, $slot->hall_id,
            ]))))
            ->all();
    }

    /**
     * The weekly times of a joint course.
     *
     * @return array<string, array<int, string>> teacher id => "day|start|end|hall"
     */
    public function jointLessons(string $semesterJointCourseId): array
    {
        return JointCourseSlot::where('semester_joint_course_id', $semesterJointCourseId)
            ->whereNotNull('teacher_id')
            ->get()
            ->toBase()
            ->groupBy('teacher_id')
            ->map(fn (Collection $slots) => $this->sorted($slots->map(fn (JointCourseSlot $slot) => implode('|', [
                strtolower($slot->day), $this->clock($slot->start_time), $this->clock($slot->end_time), $slot->hall_id,
            ]))))
            ->all();
    }

    /**
     * Papers of an exam (or resit) that a teacher invigilates, and papers of
     * their courses: those assigned to them, and those they have lessons of
     * with the class that writes the exam.
     *
     * @return array<string, array{invigilates: array<int, string>, courses: array<int, string>}>
     *         teacher id => "date|start|end|course|hall" and "date|start|end|course"
     */
    public function papers(string $examId, bool $resit): array
    {
        [$slots, $sessions, $halls, $invigilators, $exam, $slot, $hall] = $resit
            ? ['resit_exam_timetable_slots', 'resit_session_invigs', 'resit_session_halls', 'resit_invigilators', 'resit_exam_id', 'resit_slot_id', 'resit_session_hall_id']
            : ['exam_timetable_slots', 'exam_session_invigs', 'exam_session_halls', 'exam_invigilators', 'exam_id', 'exam_slot_id', 'exam_session_hall_id'];

        $papers = DB::table($slots)->where($exam, $examId)->get(['id', 'date', 'start_time', 'end_time', 'course_id', 'school_branch_id'])->keyBy('id');
        if ($papers->isEmpty()) {
            return [];
        }
        $key = fn ($paper) => implode('|', [substr((string) $paper->date, 0, 10), $this->clock($paper->start_time), $this->clock($paper->end_time), $paper->course_id]);

        $invigilates = DB::table("$sessions as session")
            ->join("$invigilators as person", 'person.id', '=', 'session.invigilator_id')
            ->leftJoin("$halls as room", 'room.id', '=', "session.$hall")
            ->join("$slots as paper", 'paper.id', '=', "session.$slot")
            ->where("paper.$exam", $examId)
            ->where('person.actorable_type', (new Teacher())->getMorphClass())
            ->get(["session.$slot as slot_id", 'person.actorable_id as teacher_id', 'room.hall_id'])
            ->groupBy('teacher_id')
            ->map(fn (Collection $rows) => $this->sorted($rows->map(fn ($row) => $key($papers[$row->slot_id]) . '|' . $row->hall_id)));

        $byCourse = $papers->groupBy('course_id');
        $active = Courses::whereIn('id', $byCourse->keys())->where('status', 'active')->pluck('id');
        $courses = TeacherCoursePreference::where('school_branch_id', $papers->first()->school_branch_id)
            ->whereIn('course_id', $active)
            ->get(['teacher_id', 'course_id'])
            ->toBase()
            ->concat(DB::table('timetable_slots as lesson')
                ->join('timetable_versions as version', 'version.id', '=', 'lesson.version_id')
                ->join('school_semesters as semester', 'semester.id', '=', 'version.school_semester_id')
                ->where('semester.school_year_id', DB::table($resit ? 'resit_exams' : 'exams')->where('id', $examId)->value('school_year_id'))
                ->whereNotNull('lesson.teacher_id')
                ->whereIn('lesson.course_id', $active)
                ->distinct()
                ->get(['lesson.teacher_id', 'lesson.course_id']))
            ->groupBy('teacher_id')
            ->map(fn (Collection $rows) => $this->sorted($rows->flatMap(fn ($row) => $byCourse[$row->course_id]->map($key))));

        return $invigilates->keys()->merge($courses->keys())->unique()
            ->mapWithKeys(fn ($teacherId) => [$teacherId => [
                'invigilates' => $invigilates[$teacherId] ?? [],
                'courses' => $courses[$teacherId] ?? [],
            ]])
            ->all();
    }

    /** @return array<int, string> teachers whose part differs between two of these lists, or is only in one */
    public static function changed(array $before, array $after): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys($before + $after)),
            fn (string $id) => ($before[$id] ?? null) !== ($after[$id] ?? null),
        ));
    }

    private function sorted(Collection $keys): array
    {
        return $keys->unique()->sort()->values()->all();
    }

    /** "08:00" from "08:00", "08:00:00" or a full datetime. */
    private function clock(mixed $time): string
    {
        return preg_match('/(\d{1,2}):(\d{2})/', (string) $time, $m) ? sprintf('%02d:%s', $m[1], $m[2]) : '';
    }
}
