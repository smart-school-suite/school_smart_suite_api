<?php

namespace App\Services\ActivationCode;

use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\ActivationCode;
use App\Models\Student;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Which school academic year a student activation is for, and when it ends.
 *
 * A student code activates the account for one school academic year of the
 * student's specialty:
 *  1. the student's own academic year, when it belongs to their specialty
 *     and has not ended;
 *  2. otherwise the specialty's academic year running today;
 *  3. otherwise its next one (the student activates ahead of the year).
 *
 * The subscription ends when that academic year ends, but never lasts longer
 * than the code's duration (365 days) counted from the later of today and
 * the year's start, so stretching an academic year can't buy extra time.
 */
class StudentActivationYear
{
    /**
     * @param Collection|null $years the branch's academic years (to avoid a
     *                               query per student when listing many)
     */
    public function forStudent(Student $student, ?Collection $years = null): ?SchoolAcademicYear
    {
        $today = $this->today();
        $years = ($years ?? SchoolAcademicYear::where('school_branch_id', $student->school_branch_id)
            ->where('specialty_id', $student->specialty_id)
            ->with('systemAcademicYear')
            ->get())
            ->filter(fn (SchoolAcademicYear $year) => $year->specialty_id === $student->specialty_id
                && $year->school_branch_id === $student->school_branch_id
                && $this->day($year->end_date) >= $today);

        $own = $years->firstWhere('id', $student->school_academic_year_id);
        if ($own) {
            return $own;
        }

        $current = $years
            ->filter(fn (SchoolAcademicYear $year) => $this->day($year->start_date) <= $today)
            ->sortByDesc(fn (SchoolAcademicYear $year) => $this->day($year->start_date))
            ->first();

        return $current ?? $years->sortBy(fn (SchoolAcademicYear $year) => $this->day($year->start_date))->first();
    }

    /** When an activation for this year with this code ends. */
    public function expiresAt(SchoolAcademicYear $year, ?ActivationCode $code = null): CarbonInterface
    {
        $yearEnd = Carbon::parse($this->day($year->end_date))->endOfDay();
        $from = Carbon::parse(max($this->today(), $this->day($year->start_date)))->startOfDay();
        $cap = $from->copy()->addDays(max(1, (int) ($code->duration ?? 365)))->endOfDay();

        return $yearEnd->lessThan($cap) ? $yearEnd : $cap;
    }

    /** "2026/2027" style label for messages and lists. */
    public function label(?SchoolAcademicYear $year): ?string
    {
        if (!$year) {
            return null;
        }
        return $year->systemAcademicYear?->name
            ?? ($this->day($year->start_date) . ' – ' . $this->day($year->end_date));
    }

    public function status(SchoolAcademicYear $year): string
    {
        $today = $this->today();
        return match (true) {
            $this->day($year->end_date) < $today => 'ended',
            $this->day($year->start_date) <= $today => 'ongoing',
            default => 'upcoming',
        };
    }

    private function today(): string
    {
        return now()->toDateString();
    }

    private function day($value): string
    {
        return substr((string) ($value instanceof CarbonInterface ? $value->toDateString() : $value), 0, 10);
    }
}
