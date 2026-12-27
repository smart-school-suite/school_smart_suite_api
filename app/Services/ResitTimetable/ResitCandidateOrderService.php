<?php

namespace App\Services\ResitTimetable;

use App\Exceptions\AppException;
use App\Models\ExamCandidateOrder\ExamCandidateOrder;
use App\Models\ResitCandidateOrder\ResitCandidateOrder;
use App\Models\ResitCandidateOrder\ResitCandidateOrderEntry;
use App\Models\ResitExam;
use App\Models\Resitexamtimetable;
use App\Models\ResitTimetable\ResitSessionHall;
use App\Models\Student;
use App\Services\ResitTimetable\Support\ResitCandidates;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which resit students sit in which hall, as ExamCandidateOrderService does
 * for exams.
 *
 * The scheduler decides how many candidates each hall of a paper takes
 * (resit_session_halls.candidate_count), not who they are. A resit exam's
 * students (everyone resitting at least one of its courses) are put in one
 * order, alphabetically or at random. Each paper takes only the students
 * resitting its course, in that order: the first hall (by name) takes the
 * first of them up to its count, the next hall the next ones, and so on. So a
 * student keeps the same place relative to the others on every paper.
 *
 * Only the order is stored, so it still applies when the timetable is
 * generated and activated again. It goes out of date when students start or
 * stop resitting: configure it again to place them.
 */
class ResitCandidateOrderService
{
    public const STATUS_NOT_CONFIGURED = 'not_configured';
    public const STATUS_CONFIGURED = 'configured';
    public const STATUS_OUTDATED = 'outdated';

    public function __construct(private ResitCandidates $resitCandidates) {}

    /** The resit exams with an active timetable, each with the state of its candidate order. */
    public function resitExams(object $currentSchool): array
    {
        $slots = Resitexamtimetable::where('school_branch_id', $currentSchool->id)
            ->with('sessionHalls:id,resit_slot_id,hall_id,candidate_count')
            ->get(['id', 'resit_exam_id']);
        if ($slots->isEmpty()) {
            return [];
        }

        $byExam = $slots->groupBy('resit_exam_id');
        $resitExams = ResitExam::where('school_branch_id', $currentSchool->id)
            ->whereIn('id', $byExam->keys())
            ->with(['examType', 'schoolYear.specialty.level', 'schoolYear.systemAcademicYear'])
            ->get();
        $orders = ResitCandidateOrder::whereIn('resit_exam_id', $resitExams->pluck('id'))->get()->keyBy('resit_exam_id');
        $ordered = ResitCandidateOrderEntry::whereIn('resit_exam_id', $resitExams->pluck('id'))
            ->get(['resit_exam_id', 'student_id'])
            ->groupBy('resit_exam_id');

        return $resitExams
            ->map(function (ResitExam $resitExam) use ($currentSchool, $byExam, $orders, $ordered) {
                $examSlots = $byExam->get($resitExam->id, collect());
                $halls = $examSlots->flatMap->sessionHalls;
                $students = $this->studentIds($currentSchool->id, $resitExam);

                return [
                    ...$this->summary($resitExam),
                    'paper_count' => $examSlots->count(),
                    'hall_count' => $halls->pluck('hall_id')->unique()->count(),
                    'candidate_count' => count($students),
                    'seat_count' => (int) $examSlots->map(fn ($slot) => $slot->sessionHalls->sum('candidate_count'))->max(),
                    'order' => $this->orderState(
                        $orders->get($resitExam->id),
                        $students,
                        $ordered->get($resitExam->id, collect())->pluck('student_id')->all(),
                    ),
                ];
            })
            ->sortBy(fn (array $exam) => ($exam['start_date'] ?? '') . $exam['exam_name'])
            ->values()
            ->all();
    }

    /**
     * One resit exam's order and, for each paper, the students of each hall.
     * Before the order is configured the halls are listed with their counts only.
     */
    public function show(object $currentSchool, string $resitExamId): array
    {
        $resitExam = $this->resitExam($currentSchool, $resitExamId);
        $byCourse = $this->resitCandidates->byCourse($currentSchool->id, $resitExam);
        $studentIds = $this->allStudents($byCourse);
        $students = Student::whereIn('id', $studentIds)->get()->keyBy('id');
        $order = ResitCandidateOrder::where('resit_exam_id', $resitExam->id)->first();
        $entries = $order
            ? ResitCandidateOrderEntry::where('resit_exam_id', $resitExam->id)->orderBy('position')->pluck('student_id')->map(fn ($id) => (string) $id)
            : collect();
        $current = array_flip($studentIds);
        $sequence = $entries->filter(fn ($id) => isset($current[$id]) && $students->has($id))->values();
        $inOrder = $entries->flip();
        $unordered = $order ? collect($studentIds)->reject(fn ($id) => $inOrder->has($id))->values() : collect();

        return [
            'exam' => $this->summary($resitExam),
            'candidate_count' => count($studentIds),
            'order' => $this->orderState($order, $studentIds, $entries->all()),
            // Students who started resitting since the order was made: no hall until it is made again.
            'unordered' => $unordered->map(fn ($id) => $this->candidate($students->get($id), $id, null))->all(),
            'papers' => $this->slots($resitExam)
                ->map(fn (Resitexamtimetable $slot) => $this->paper($slot, $byCourse[$slot->course_id] ?? [], $order ? $sequence : null, $students))
                ->all(),
        ];
    }

    /**
     * The wall lists of several resit exams (one exam type, every specialty):
     * each sitting with its halls and their candidates, shared halls merged.
     *
     * @param string[] $resitExamIds
     */
    public function sheets(object $currentSchool, array $resitExamIds): array
    {
        return app(\App\Services\ExamTimetable\CandidateSheetBuilder::class)
            ->build($resitExamIds, fn (string $id) => $this->show($currentSchool, $id));
    }

    /** Puts the resit exam's students in order, alphabetically or at random, replacing any earlier order. */
    public function configure(object $currentSchool, string $resitExamId, string $method): array
    {
        if (!in_array($method, ExamCandidateOrder::METHODS, true)) {
            throw new AppException("Unknown candidate order method {$method}.", 422, 'Unknown Method', 'Choose to order the candidates alphabetically or at random.');
        }

        $resitExam = $this->resitExam($currentSchool, $resitExamId);
        if ($this->slots($resitExam)->isEmpty()) {
            throw new AppException("Resit exam {$resitExamId} has no active timetable.", 422, 'No Timetable Yet', 'Generate and activate a timetable for this resit exam first: its halls decide how many candidates sit in each one.');
        }

        $students = Student::whereIn('id', $this->studentIds($currentSchool->id, $resitExam))->get();
        if ($students->isEmpty()) {
            throw new AppException("Resit exam {$resitExamId} has no candidates.", 422, 'No Candidates', 'No student resits a course of this resit exam yet.');
        }

        $ordered = $method === ExamCandidateOrder::METHOD_RANDOM
            ? $students->shuffle()->values()
            : $students->sortBy(fn (Student $student) => $this->sortKey($student), SORT_NATURAL | SORT_FLAG_CASE)->values();

        DB::transaction(function () use ($resitExam, $method, $ordered) {
            ResitCandidateOrderEntry::where('resit_exam_id', $resitExam->id)->delete();
            $now = now();
            $rows = $ordered->map(fn (Student $student, int $index) => [
                'id' => (string) Str::uuid(),
                'resit_exam_id' => $resitExam->id,
                'student_id' => $student->id,
                'position' => $index + 1,
                'school_branch_id' => $resitExam->school_branch_id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                ResitCandidateOrderEntry::query()->insert($chunk);
            }

            $order = ResitCandidateOrder::firstOrNew(['resit_exam_id' => $resitExam->id]);
            $order->fill(['school_branch_id' => $resitExam->school_branch_id, 'method' => $method, 'candidate_count' => $ordered->count()]);
            // A new order is a change even with the same method and count.
            $order->updated_at = $now;
            $order->save();
        });

        return $this->show($currentSchool, $resitExamId);
    }

    /** Removes the resit exam's order: its halls go back to counts only. */
    public function reset(object $currentSchool, string $resitExamId): void
    {
        $resitExam = $this->resitExam($currentSchool, $resitExamId);

        DB::transaction(function () use ($resitExam) {
            ResitCandidateOrderEntry::where('resit_exam_id', $resitExam->id)->delete();
            ResitCandidateOrder::where('resit_exam_id', $resitExam->id)->delete();
        });
    }

    /** @param string[] $current the students resitting now  @param string[] $ordered the students in the stored order */
    private function orderState(?ResitCandidateOrder $order, array $current, array $ordered): array
    {
        $added = $order ? count(array_diff($current, $ordered)) : 0;
        $removed = $order ? count(array_diff($ordered, $current)) : 0;

        return [
            'status' => match (true) {
                $order === null => self::STATUS_NOT_CONFIGURED,
                $added > 0 || $removed > 0 => self::STATUS_OUTDATED,
                default => self::STATUS_CONFIGURED,
            },
            'method' => $order?->method,
            'configured_at' => $order?->updated_at?->toIso8601String(),
            'ordered_count' => count(array_intersect($ordered, $current)),
            'added_since' => $added,
            'removed_since' => $removed,
        ];
    }

    /**
     * A paper and its halls. With a sequence, the paper's own students (those
     * resitting its course) fill its halls in that order; positions count
     * within the paper. Students past the last hall are unplaced.
     *
     * @param string[] $courseStudents
     */
    private function paper(Resitexamtimetable $slot, array $courseStudents, ?Collection $sequence, Collection $students): array
    {
        $halls = $slot->sessionHalls
            ->sortBy(fn (ResitSessionHall $session) => mb_strtolower($session->hall?->name ?? ''), SORT_NATURAL)
            ->values();
        $mine = array_flip($courseStudents);
        $own = $sequence ? $sequence->filter(fn ($id) => isset($mine[$id]))->values() : collect();
        $offset = 0;
        $rows = $halls->map(function (ResitSessionHall $session) use ($own, $students, &$offset) {
            $seats = (int) $session->candidate_count;
            $taken = $own->slice($offset, $seats)->values();
            $start = $offset;
            $offset += $seats;

            return [
                'id' => $session->id,
                'hall_id' => $session->hall_id,
                'hall_name' => $session->hall?->name,
                'hall_location' => $session->hall?->location,
                'seats' => $seats,
                'candidates' => $taken->map(fn ($id, $i) => $this->candidate($students->get($id), $id, $start + $i + 1))->all(),
            ];
        });
        $unplaced = $own->slice($offset)->values();
        $course = $slot->course;

        return [
            'id' => $slot->id,
            'course_id' => $slot->course_id,
            'course_title' => $course?->course_title,
            'course_code' => $course?->course_code,
            'date' => $slot->date?->format('Y-m-d'),
            'start_time' => $this->clock($slot, 'start_time'),
            'end_time' => $this->clock($slot, 'end_time'),
            // A resit paper has its own candidates: the students resitting the course.
            'candidate_count' => count($courseStudents),
            'seat_count' => $halls->sum('candidate_count'),
            'halls' => $rows->all(),
            'unplaced' => $unplaced->map(fn ($id, $i) => $this->candidate($students->get($id), $id, $offset + $i + 1))->all(),
        ];
    }

    private function candidate(?Student $student, string $studentId, ?int $position): array
    {
        $name = trim(($student?->first_name ?? '') . ' ' . ($student?->last_name ?? ''));

        return [
            'candidate_id' => $studentId,
            'student_id' => $studentId,
            'position' => $position,
            'name' => $name !== '' ? $name : ($student?->name ?? 'Unknown student'),
            'first_name' => $student?->first_name,
            'last_name' => $student?->last_name,
            'matricule' => $student?->matricule,
        ];
    }

    /** Last name, then first name, then the full name, as a school sorts a register. */
    private function sortKey(Student $student): string
    {
        $last = trim((string) ($student->last_name ?? ''));
        $first = trim((string) ($student->first_name ?? ''));
        $key = $last !== '' || $first !== '' ? "{$last} {$first}" : (string) ($student->name ?? '');

        return mb_strtolower(trim($key) . ' ' . $student->id);
    }

    /** @return string[] everyone resitting at least one course of the resit exam */
    private function studentIds(string $branchId, ResitExam $resitExam): array
    {
        return $this->allStudents($this->resitCandidates->byCourse($branchId, $resitExam));
    }

    private function allStudents(array $byCourse): array
    {
        return collect($byCourse)->flatten()->map(fn ($id) => (string) $id)->unique()->values()->all();
    }

    private function resitExam(object $currentSchool, string $resitExamId): ResitExam
    {
        $resitExam = ResitExam::where('school_branch_id', $currentSchool->id)
            ->with(['examType', 'schoolYear.specialty.level', 'schoolYear.systemAcademicYear'])
            ->find($resitExamId);
        if (!$resitExam) {
            throw new AppException("Resit exam {$resitExamId} not found.", 404, 'Resit Exam Not Found', 'This resit exam was not found. It may have been deleted.');
        }

        return $resitExam;
    }

    private function slots(ResitExam $resitExam): Collection
    {
        return Resitexamtimetable::where('resit_exam_id', $resitExam->id)
            ->where('school_branch_id', $resitExam->school_branch_id)
            ->with(['course', 'sessionHalls.hall'])
            ->get()
            ->sortBy(fn (Resitexamtimetable $slot) => $slot->date?->format('Y-m-d') . ' ' . $this->clock($slot, 'start_time'))
            ->values();
    }

    private function summary(ResitExam $resitExam): array
    {
        $type = $resitExam->examType;
        $specialty = $resitExam->schoolYear?->specialty;

        return [
            'resit_exam_id' => $resitExam->id,
            'exam_name' => $type?->exam_name ?? 'Resit',
            'semester' => $type?->semesterLabel(),
            'specialty_name' => $specialty?->specialty_name,
            'level_name' => $specialty?->level?->name,
            'academic_year' => $resitExam->schoolYear?->systemAcademicYear?->name,
            'start_date' => $resitExam->start_date ? Carbon::parse($resitExam->start_date)->format('Y-m-d') : null,
            'end_date' => $resitExam->end_date ? Carbon::parse($resitExam->end_date)->format('Y-m-d') : null,
        ];
    }

    /** "HH:MM" from the column as stored ("08:00", "08:00:00" or a full datetime). */
    private function clock(Model $slot, string $column): string
    {
        $raw = (string) $slot->getRawOriginal($column);

        return preg_match('/(\d{1,2}):(\d{2})/', $raw, $m) ? sprintf('%02d:%s', $m[1], $m[2]) : '00:00';
    }
}
