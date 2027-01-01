<?php

namespace App\Http\Resources\StudentTransfer;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A transfer request as the Transfers page lists it. */
class StudentTransferRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $branch = fn($branch) => $branch ? [
            'id' => $branch->id,
            'name' => $branch->name,
            'abbreviation' => $branch->abbreviation,
            'city' => $branch->city,
            'school_name' => $branch->school?->name,
        ] : null;
        $placement = fn($enrollment) => $enrollment ? [
            'specialty' => $enrollment->specialty?->specialty_name,
            'level' => $enrollment->specialty?->level?->name,
            'academic_year' => $enrollment->schoolAcademicYear?->systemAcademicYear?->name,
            'enrolled_at' => $enrollment->enrolled_at?->toDateString(),
        ] : null;
        $person = fn($admin) => $admin ? (trim((string) $admin->name) ?: trim("{$admin->first_name} {$admin->last_name}")) : null;

        return [
            'id' => $this->id,
            'status' => $this->status,
            'reason' => $this->reason,
            'decision_note' => $this->decision_note,
            'student' => [
                'id' => $this->student?->id,
                'name' => $this->student?->name,
                'matricule' => $this->student?->matricule,
                'profile_picture_url' => $this->student?->currentAvatar?->url,
            ],
            'from_school_branch' => $branch($this->fromSchoolBranch),
            'to_school_branch' => $branch($this->toSchoolBranch),
            'same_school' => $this->fromSchoolBranch && $this->toSchoolBranch && $this->fromSchoolBranch->school_id === $this->toSchoolBranch->school_id,
            'from_placement' => $placement($this->fromEnrollment),
            'to_placement' => $placement($this->toEnrollment),
            'requested_by' => $person($this->requester),
            'decided_by' => $person($this->decider),
            'requested_at' => $this->created_at?->toIso8601String(),
            'decided_at' => $this->decided_at?->toIso8601String(),
        ];
    }
}
