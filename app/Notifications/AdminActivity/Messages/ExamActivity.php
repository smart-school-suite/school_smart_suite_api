<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Constant\Authorization\Permissions\Exam\ExamPermissions;
use App\Models\Exam\Exam;
use App\Notifications\AdminActivity\AdminActivity;
use Carbon\Carbon;
use Throwable;

class ExamActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'exam';
    }

    protected static function permission(): ?string
    {
        return ExamPermissions::VIEW;
    }

    protected static function one(?string $name): string
    {
        return 'the exam ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['start_date' => 'start date', 'end_date' => 'end date', 'max_score' => 'maximum score', 'grades_category_id' => 'grade scale'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'deleted' => $many
                ? 'Their candidate lists were removed with them.'
                : 'Its candidate list was removed with it.',
            default => null,
        };
    }

    /** "First Semester Exam – Computer Science (Level 200)". */
    public static function label(Exam $exam): string
    {
        $exam->loadMissing(['examType', 'schoolYear.specialty.level']);
        $name = trim((string) ($exam->examType?->exam_name ?? 'Exam'));
        $specialty = $exam->schoolYear?->specialty;

        return $specialty ? $name . ' – ' . SpecialtyActivity::label($specialty) : $name;
    }

    /**
     * A new exam, with its dates, and the copies created automatically for
     * other specialties whose semester has the same dates.
     */
    public static function createdWithCopies(Exam $exam, iterable $copies = []): AdminActivity
    {
        $copyNames = [];
        foreach ($copies as $copy) {
            $copyNames[] = static::specialtyOf($copy) ?: static::label($copy);
        }

        $message = ':actor created ' . static::one(static::label($exam)) . '.';
        $dates = static::dates($exam->start_date, $exam->end_date);
        if ($dates !== '') {
            $message .= " It runs {$dates}.";
        }
        if ($copyNames !== []) {
            $message .= ' It was also created automatically for ' . AdminActivity::count(count($copyNames), 'other specialty', 'other specialties')
                . ' with the same semester dates: ' . AdminActivity::names($copyNames, 4) . '.';
        }
        $message .= ' Candidate lists are being prepared.';

        return new AdminActivity(
            type: 'exam_created',
            title: 'New exam created',
            message: $message,
            permission: static::permission(),
            subject: array_filter([
                'type' => 'exam',
                'id' => $exam->id,
                'name' => static::label($exam),
                'copies' => count($copyNames) ?: null,
            ]),
        );
    }

    private static function specialtyOf(Exam $exam): string
    {
        $exam->loadMissing(['schoolYear.specialty.level']);
        $specialty = $exam->schoolYear?->specialty;

        return $specialty ? SpecialtyActivity::label($specialty) : '';
    }

    /** "from 12 Jan to 20 Jan 2027", "on 12 Jan 2027", or "". */
    private static function dates($start, $end): string
    {
        try {
            $start = $start ? Carbon::parse($start) : null;
            $end = $end ? Carbon::parse($end) : null;
        } catch (Throwable) {
            return '';
        }
        if (!$start) {
            return '';
        }
        if (!$end || $start->isSameDay($end)) {
            return 'on ' . $start->format('j M Y');
        }

        $from = $start->year === $end->year ? $start->format('j M') : $start->format('j M Y');

        return "from {$from} to " . $end->format('j M Y');
    }
}
