<?php

namespace App\Services\ExamTimetable;

use App\Exceptions\AppException;

/**
 * The lists posted on the walls on exam days, for several exams at once
 * (every specialty sitting one exam type): for each sitting (a date and a
 * time), every hall with the candidates who sit in it, whichever exam they
 * belong to. A hall two specialties share at the same time is one list.
 *
 * It works on what the candidate order services show for each exam, so the
 * halls and candidates are exactly the ones those pages list. Seats are
 * numbered within each hall: its first group takes seats 1 to n, the next
 * group the following ones.
 */
class CandidateSheetBuilder
{
    /**
     * @param string[] $examIds
     * @param callable(string $examId): array $show one exam's candidate order (the services' show())
     */
    public function build(array $examIds, callable $show): array
    {
        $examIds = array_values(array_unique(array_filter($examIds)));
        if (!$examIds) {
            throw new AppException('No exams were chosen.', 422, 'No Exams Chosen', 'Choose the exam to download the candidate lists of.');
        }

        $exams = [];
        $sittings = [];

        foreach ($examIds as $examId) {
            $order = $show($examId);
            // Resit summaries name it resit_exam_id: the sheet calls every exam's id exam_id.
            $summary = ['exam_id' => $examId, ...$order['exam']];
            $exams[] = [
                ...$summary,
                'candidate_count' => $order['candidate_count'],
                'order' => $order['order'],
                'unordered_count' => count($order['unordered'] ?? []),
            ];

            foreach ($order['papers'] as $paper) {
                if (!$paper['date']) {
                    continue;
                }
                $key = "{$paper['date']} {$paper['start_time']}-{$paper['end_time']}";
                $sittings[$key] ??= [
                    'key' => $key,
                    'date' => $paper['date'],
                    'start_time' => $paper['start_time'],
                    'end_time' => $paper['end_time'],
                    'halls' => [],
                    'papers' => [],
                    'unplaced' => [],
                ];

                $group = [
                    'exam_id' => $summary['exam_id'],
                    'specialty_name' => $summary['specialty_name'],
                    'level_name' => $summary['level_name'],
                    'course_title' => $paper['course_title'],
                    'course_code' => $paper['course_code'],
                ];
                $sittings[$key]['papers'][] = [...$group, 'ordered' => $order['order']['status'] !== ExamCandidateOrderService::STATUS_NOT_CONFIGURED];

                foreach ($paper['halls'] as $hall) {
                    $sittings[$key]['halls'][$hall['hall_id']] ??= [
                        'hall_id' => $hall['hall_id'],
                        'hall_name' => $hall['hall_name'],
                        'hall_location' => $hall['hall_location'],
                        'seats' => 0,
                        'groups' => [],
                    ];
                    $sittings[$key]['halls'][$hall['hall_id']]['seats'] += (int) $hall['seats'];
                    $sittings[$key]['halls'][$hall['hall_id']]['groups'][] = [
                        ...$group,
                        'seats' => (int) $hall['seats'],
                        'candidates' => array_map(fn (array $candidate) => [
                            'student_id' => $candidate['student_id'],
                            'name' => $candidate['name'],
                            'first_name' => $candidate['first_name'] ?? null,
                            'last_name' => $candidate['last_name'] ?? null,
                            'matricule' => $candidate['matricule'],
                        ], $hall['candidates']),
                    ];
                }

                if ($paper['unplaced']) {
                    $sittings[$key]['unplaced'][] = [...$group, 'count' => count($paper['unplaced'])];
                }
            }
        }

        ksort($sittings);

        return [
            'exams' => collect($exams)->sortBy(fn (array $exam) => mb_strtolower(($exam['specialty_name'] ?? '') . ' ' . ($exam['level_name'] ?? '')))->values()->all(),
            'sittings' => array_values(array_map(fn (array $sitting) => [
                ...$sitting,
                'halls' => $this->numberSeats($sitting['halls']),
            ], $sittings)),
        ];
    }

    /** Halls by name; each hall's groups by specialty, seats numbered through them. */
    private function numberSeats(array $halls): array
    {
        return collect($halls)
            ->sortBy(fn (array $hall) => mb_strtolower($hall['hall_name'] ?? ''), SORT_NATURAL)
            ->map(function (array $hall) {
                $seat = 0;
                $hall['groups'] = collect($hall['groups'])
                    ->sortBy(fn (array $group) => mb_strtolower(($group['specialty_name'] ?? '') . ' ' . ($group['level_name'] ?? '') . ' ' . ($group['course_title'] ?? '')))
                    ->map(function (array $group) use (&$seat) {
                        $group['first_seat'] = $seat + 1;
                        $group['candidates'] = array_map(function (array $candidate) use (&$seat) {
                            return ['seat' => ++$seat, ...$candidate];
                        }, $group['candidates']);
                        return $group;
                    })
                    ->values()
                    ->all();
                $hall['candidate_count'] = $seat;
                return $hall;
            })
            ->values()
            ->all();
    }
}
