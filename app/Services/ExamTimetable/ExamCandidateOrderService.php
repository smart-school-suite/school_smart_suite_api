<?php

namespace App\Services\ExamTimetable;

use App\Exceptions\AppException;
use App\Models\Exam\Exam;
use App\Models\Exam\ExamCandidate;
use App\Models\ExamCandidateOrder\ExamCandidateOrder;
use App\Models\ExamCandidateOrder\ExamCandidateOrderEntry;
use App\Models\ExamTimetable\ExamSessionHall;
use App\Models\ExamTimetable\ExamTimetableSlot;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which candidates sit in which hall.
 *
 * The scheduler decides how many candidates each hall of a paper takes
 * (exam_session_halls.candidate_count), not who they are. An exam's
 * candidates are put in one order, alphabetically or at random, and each
 * paper's halls are filled in that order: the first hall (by name) takes the
 * first candidates up to its count, the next hall the next ones, and so on.
 * With the same halls on every paper a candidate stays in the same hall.
 *
 * Only the order is stored, so it still applies when the timetable is
 * generated and activated again. It goes out of date when candidates are
 * added to or removed from the exam: configure it again to place them.
 */
class ExamCandidateOrderService
{
    public const STATUS_NOT_CONFIGURED = 'not_configured';
    public const STATUS_CONFIGURED = 'configured';
    public const STATUS_OUTDATED = 'outdated';

    /** The exams with an active timetable, each with the state of its candidate order. */
    public function exams(object $currentSchool): array
    {
        $slots = ExamTimetableSlot::where('school_branch_id', $currentSchool->id)
            ->with('examSessionHall:id,exam_slot_id,hall_id,candidate_count')
            ->get(['id', 'exam_id']);
        if ($slots->isEmpty()) {
            return [];
        }

        $byExam = $slots->groupBy('exam_id');
        $exams = Exam::where('school_branch_id', $currentSchool->id)
            ->whereIn('id', $byExam->keys())
            ->with(['examType', 'schoolYear.specialty.level', 'schoolYear.systemAcademicYear'])
            ->get();
        $orders = ExamCandidateOrder::whereIn('exam_id', $exams->pluck('id'))->get()->keyBy('exam_id');
        $candidates = ExamCandidate::whereIn('exam_id', $exams->pluck('id'))
            ->selectRaw('exam_id, COUNT(*) as total')
            ->groupBy('exam_id')
            ->pluck('total', 'exam_id');
        $ordered = ExamCandidateOrderEntry::whereIn('exam_id', $exams->pluck('id'))
            ->selectRaw('exam_id, COUNT(*) as total')
            ->groupBy('exam_id')
            ->pluck('total', 'exam_id');

        return $exams
            ->map(function (Exam $exam) use ($byExam, $orders, $candidates, $ordered) {
                $examSlots = $byExam->get($exam->id, collect());
                $halls = $examSlots->flatMap->examSessionHall;
                $candidateCount = (int) ($candidates[$exam->id] ?? 0);

                return [
                    ...$this->examSummary($exam),
                    'paper_count' => $examSlots->count(),
                    'hall_count' => $halls->pluck('hall_id')->unique()->count(),
                    'candidate_count' => $candidateCount,
                    // The most candidates one paper's halls can take.
                    'seat_count' => (int) $examSlots->map(fn ($slot) => $slot->examSessionHall->sum('candidate_count'))->max(),
                    'order' => $this->orderState($orders->get($exam->id), $candidateCount, (int) ($ordered[$exam->id] ?? 0)),
                ];
            })
            ->sortBy(fn (array $exam) => ($exam['start_date'] ?? '') . $exam['exam_name'])
            ->values()
            ->all();
    }

    /**
     * One exam's order and, for each paper, the candidates of each hall.
     * Before the order is configured the halls are listed with their counts only.
     */
    public function show(object $currentSchool, string $examId): array
    {
        $exam = $this->exam($currentSchool, $examId);
        $slots = $this->slots($exam);
        $candidates = ExamCandidate::where('exam_id', $exam->id)->with('student')->get()->keyBy('id');
        $order = ExamCandidateOrder::where('exam_id', $exam->id)->first();
        $entries = $order
            ? ExamCandidateOrderEntry::where('exam_id', $exam->id)->orderBy('position')->pluck('candidate_id')
            : collect();
        $sequence = $entries->filter(fn ($id) => $candidates->has($id))->values()
            ->map(fn ($id) => $candidates->get($id));
        $inOrder = $entries->flip();
        $unordered = $order
            ? $candidates->reject(fn ($candidate) => $inOrder->has($candidate->id))->values()
            : collect();

        return [
            'exam' => $this->examSummary($exam),
            'candidate_count' => $candidates->count(),
            'order' => $this->orderState($order, $candidates->count(), $sequence->count()),
            // Candidates added since the order was made: they have no hall until it is made again.
            'unordered' => $unordered->map(fn ($candidate) => $this->candidate($candidate, null))->all(),
            'papers' => $slots->map(fn (ExamTimetableSlot $slot) => $this->paper($slot, $order ? $sequence : null))->all(),
        ];
    }

    /**
     * The wall lists of several exams (one exam type, every specialty): each
     * sitting with its halls and their candidates, halls shared by exams merged.
     *
     * @param string[] $examIds
     */
    public function sheets(object $currentSchool, array $examIds): array
    {
        return app(CandidateSheetBuilder::class)->build($examIds, fn (string $examId) => $this->show($currentSchool, $examId));
    }

    /** Puts the exam's candidates in order, alphabetically or at random, replacing any earlier order. */
    public function configure(object $currentSchool, string $examId, string $method): array
    {
        if (!in_array($method, ExamCandidateOrder::METHODS, true)) {
            throw new AppException("Unknown candidate order method {$method}.", 422, 'Unknown Method', 'Choose to order the candidates alphabetically or at random.');
        }

        $exam = $this->exam($currentSchool, $examId);
        if ($this->slots($exam)->isEmpty()) {
            throw new AppException("Exam {$examId} has no active timetable.", 422, 'No Timetable Yet', 'Generate and activate a timetable for this exam first: its halls decide how many candidates sit in each one.');
        }

        $candidates = ExamCandidate::where('exam_id', $exam->id)->with('student')->get();
        if ($candidates->isEmpty()) {
            throw new AppException("Exam {$examId} has no candidates.", 422, 'No Candidates', 'This exam has no candidates yet. Add them on the exam candidates page, then try again.');
        }

        $ordered = $method === ExamCandidateOrder::METHOD_RANDOM
            ? $candidates->shuffle()->values()
            : $candidates->sortBy(fn (ExamCandidate $candidate) => $this->sortKey($candidate), SORT_NATURAL | SORT_FLAG_CASE)->values();

        DB::transaction(function () use ($exam, $method, $ordered) {
            ExamCandidateOrderEntry::where('exam_id', $exam->id)->delete();
            $now = now();
            $rows = $ordered->map(fn (ExamCandidate $candidate, int $index) => [
                'id' => (string) Str::uuid(),
                'exam_id' => $exam->id,
                'candidate_id' => $candidate->id,
                'position' => $index + 1,
                'school_branch_id' => $exam->school_branch_id,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                ExamCandidateOrderEntry::query()->insert($chunk);
            }

            $order = ExamCandidateOrder::firstOrNew(['exam_id' => $exam->id]);
            $order->fill(['school_branch_id' => $exam->school_branch_id, 'method' => $method, 'candidate_count' => $ordered->count()]);
            // A new order is a change even with the same method and count.
            $order->updated_at = $now;
            $order->save();
        });

        return $this->show($currentSchool, $examId);
    }

    /** Removes the exam's order: its halls go back to counts only. */
    public function reset(object $currentSchool, string $examId): void
    {
        $exam = $this->exam($currentSchool, $examId);

        DB::transaction(function () use ($exam) {
            ExamCandidateOrderEntry::where('exam_id', $exam->id)->delete();
            ExamCandidateOrder::where('exam_id', $exam->id)->delete();
        });
    }

    private function orderState(?ExamCandidateOrder $order, int $candidateCount, int $orderedCount): array
    {
        $status = match (true) {
            $order === null => self::STATUS_NOT_CONFIGURED,
            // Candidates removed since leave the order (their entries go with them), added ones are missing.
            $orderedCount !== $candidateCount || $orderedCount !== $order->candidate_count => self::STATUS_OUTDATED,
            default => self::STATUS_CONFIGURED,
        };

        return [
            'status' => $status,
            'method' => $order?->method,
            'configured_at' => $order?->updated_at?->toIso8601String(),
            'ordered_count' => $orderedCount,
            'added_since' => $order ? max(0, $candidateCount - $orderedCount) : 0,
            'removed_since' => $order ? max(0, $order->candidate_count - $orderedCount) : 0,
        ];
    }

    /**
     * A paper and its halls. With a sequence, each hall takes the next
     * candidates up to its count; candidates past the last hall are unplaced.
     */
    private function paper(ExamTimetableSlot $slot, ?Collection $sequence): array
    {
        $halls = $slot->examSessionHall
            ->sortBy(fn (ExamSessionHall $session) => mb_strtolower($session->hall?->name ?? ''), SORT_NATURAL)
            ->values();
        $offset = 0;
        $rows = $halls->map(function (ExamSessionHall $session) use ($sequence, &$offset) {
            $seats = (int) $session->candidate_count;
            $taken = $sequence ? $sequence->slice($offset, $seats)->values() : collect();
            $start = $offset;
            $offset += $seats;

            return [
                'id' => $session->id,
                'hall_id' => $session->hall_id,
                'hall_name' => $session->hall?->name,
                'hall_location' => $session->hall?->location,
                'seats' => $seats,
                'candidates' => $taken->map(fn ($candidate, $i) => $this->candidate($candidate, $start + $i + 1))->all(),
            ];
        });
        $unplaced = $sequence ? $sequence->slice($offset)->values() : collect();
        $course = $slot->course;

        return [
            'id' => $slot->id,
            'course_id' => $slot->course_id,
            'course_title' => $course?->course_title,
            'course_code' => $course?->course_code,
            'date' => $slot->date?->format('Y-m-d'),
            'start_time' => $this->clock($slot, 'start_time'),
            'end_time' => $this->clock($slot, 'end_time'),
            'seat_count' => $halls->sum('candidate_count'),
            'halls' => $rows->all(),
            'unplaced' => $unplaced->map(fn ($candidate, $i) => $this->candidate($candidate, $offset + $i + 1))->all(),
        ];
    }

    private function candidate(ExamCandidate $candidate, ?int $position): array
    {
        $student = $candidate->student;

        return [
            'candidate_id' => $candidate->id,
            'student_id' => $candidate->student_id,
            'position' => $position,
            'name' => $this->displayName($candidate),
            'first_name' => $student?->first_name,
            'last_name' => $student?->last_name,
            'matricule' => $student?->matricule,
        ];
    }

    /** Last name, then first name, then the full name, as a school sorts a register. */
    private function sortKey(ExamCandidate $candidate): string
    {
        $student = $candidate->student;
        $last = trim((string) ($student?->last_name ?? ''));
        $first = trim((string) ($student?->first_name ?? ''));
        $key = $last !== '' || $first !== '' ? "{$last} {$first}" : (string) ($student?->name ?? '');

        return mb_strtolower(trim($key) . ' ' . $candidate->id);
    }

    private function displayName(ExamCandidate $candidate): string
    {
        $student = $candidate->student;
        $name = trim(($student?->first_name ?? '') . ' ' . ($student?->last_name ?? ''));

        return $name !== '' ? $name : ($student?->name ?? 'Unknown student');
    }

    private function exam(object $currentSchool, string $examId): Exam
    {
        $exam = Exam::where('school_branch_id', $currentSchool->id)
            ->with(['examType', 'schoolYear.specialty.level', 'schoolYear.systemAcademicYear'])
            ->find($examId);
        if (!$exam) {
            throw new AppException("Exam {$examId} not found.", 404, 'Exam Not Found', 'This exam was not found. It may have been deleted.');
        }

        return $exam;
    }

    private function slots(Exam $exam): Collection
    {
        return ExamTimetableSlot::where('exam_id', $exam->id)
            ->where('school_branch_id', $exam->school_branch_id)
            ->with(['course', 'examSessionHall.hall'])
            ->get()
            ->sortBy(fn (ExamTimetableSlot $slot) => $slot->date?->format('Y-m-d') . ' ' . $this->clock($slot, 'start_time'))
            ->values();
    }

    private function examSummary(Exam $exam): array
    {
        $type = $exam->examType;
        $specialty = $exam->schoolYear?->specialty;

        return [
            'exam_id' => $exam->id,
            'exam_name' => $type?->exam_name ?? 'Exam',
            'semester' => $type?->semesterLabel(),
            'specialty_name' => $specialty?->specialty_name,
            'level_name' => $specialty?->level?->name,
            'academic_year' => $exam->schoolYear?->systemAcademicYear?->name,
            'start_date' => $exam->start_date ? Carbon::parse($exam->start_date)->format('Y-m-d') : null,
            'end_date' => $exam->end_date ? Carbon::parse($exam->end_date)->format('Y-m-d') : null,
        ];
    }

    /** "HH:MM" from the column as stored ("08:00", "08:00:00" or a full datetime). */
    private function clock(Model $slot, string $column): string
    {
        $raw = (string) $slot->getRawOriginal($column);

        return preg_match('/(\d{1,2}):(\d{2})/', $raw, $m) ? sprintf('%02d:%s', $m[1], $m[2]) : '00:00';
    }
}
