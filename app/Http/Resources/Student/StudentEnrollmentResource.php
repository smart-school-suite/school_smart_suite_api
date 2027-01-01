<?php

namespace App\Http\Resources\Student;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One enrolment of a student: where, when, in which year and specialty, and how it stands. */
class StudentEnrollmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $year = $this->whenLoaded('schoolAcademicYear');

        return [
            'id' => $this->id,
            'status' => $this->enrollment_status,
            'is_current' => $this->isCurrent(),
            'enrolled_at' => $this->enrolled_at?->toDateString(),
            'ended_at' => $this->ended_at?->toDateString(),
            'school_branch' => $this->whenLoaded('schoolBranch', fn() => [
                'id' => $this->schoolBranch?->id,
                'name' => $this->schoolBranch?->name,
                'abbreviation' => $this->schoolBranch?->abbreviation,
            ]),
            'specialty' => $this->whenLoaded('specialty', fn() => [
                'id' => $this->specialty?->id,
                'name' => $this->specialty?->specialty_name,
                'level_name' => $this->specialty?->level?->name,
                'level' => $this->specialty?->level?->level,
            ]),
            // Empty for enrolments made before enrolments existed whose year could not be determined.
            'academic_year' => $this->school_academic_year_id && $this->schoolAcademicYear ? [
                'id' => $this->schoolAcademicYear->id,
                'name' => $this->schoolAcademicYear->systemAcademicYear?->name,
                'start_date' => substr((string) $this->schoolAcademicYear->start_date, 0, 10),
                'end_date' => substr((string) $this->schoolAcademicYear->end_date, 0, 10),
            ] : null,
        ];
    }
}
