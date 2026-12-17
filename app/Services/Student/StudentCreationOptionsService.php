<?php

namespace App\Services\Student;

use App\Models\Gender;
use App\Models\Parents;
use App\Models\Specialty;
use App\Models\Student;
use App\Models\Studentbatch;
use App\Models\StudentParentRelationship;
use App\Models\StudentSource;
use Illuminate\Support\Str;

/**
 * Everything the "add students" drawer needs in one request: the
 * specialties to admit into (with how many students each has), the lists
 * the form picks from, and what is already taken (emails, matricules) so
 * the drawer can warn before submitting. Email domains are the school's
 * most used ones, then common providers, for the email suggestions.
 */
class StudentCreationOptionsService
{
    public const COMMON_EMAIL_DOMAINS = ['gmail.com', 'yahoo.com', 'icloud.com', 'outlook.com', 'hotmail.com'];

    public function getCreationOptions(object $currentSchool): array
    {
        $branchId = $currentSchool->id;

        $specialties = Specialty::where('school_branch_id', $branchId)
            ->where('status', 'active')
            ->with(['level:id,name,level', 'department:id,department_name'])
            ->withCount(['student as students_count' => fn ($query) => $query->where('dropout_status', false)])
            ->orderBy('specialty_name')
            ->get()
            ->map(fn (Specialty $specialty) => [
                'id' => $specialty->id,
                'specialty_name' => $specialty->specialty_name,
                'level_name' => $specialty->level?->name,
                'level' => $specialty->level?->level,
                'department_name' => $specialty->department?->department_name,
                'students_count' => (int) $specialty->students_count,
                'label' => trim($specialty->specialty_name . ' · ' . ($specialty->level?->name ?? '')),
            ])
            ->values();

        $students = Student::where('school_branch_id', $branchId)->get(['email', 'matricule', 'name']);

        return [
            'specialties' => $specialties,
            'batches' => Studentbatch::where('school_branch_id', $branchId)
                ->where('status', 'active')
                ->orderByDesc('created_at')
                ->get(['id', 'name'])
                ->values(),
            'guardians' => Parents::where('school_branch_id', $branchId)
                ->orderBy('name')
                ->get(['id', 'name', 'phone'])
                ->values(),
            'genders' => Gender::where('status', 'active')->get(['id', 'name'])->values(),
            'relationships' => StudentParentRelationship::where('status', 'active')->get(['id', 'name'])->values(),
            'sources' => StudentSource::where('status', 'active')->get(['id', 'name', 'description'])->values(),
            'taken' => [
                'emails' => $students->pluck('email')->filter()->map(fn ($email) => Str::lower($email))->unique()->values(),
                'matricules' => $students->pluck('matricule')->filter()->map(fn ($matricule) => Str::upper($matricule))->unique()->values(),
                'names' => $students->pluck('name')->filter()->map(fn ($name) => Str::lower($name))->unique()->values(),
            ],
            'email_domains' => $this->emailDomains($students->pluck('email')),
        ];
    }

    /** The school's most used domains first, then the common providers. */
    private function emailDomains($emails): array
    {
        $used = collect($emails)
            ->filter()
            ->map(fn ($email) => Str::lower(Str::after($email, '@')))
            ->filter(fn ($domain) => str_contains($domain, '.'))
            ->countBy()
            ->sortDesc()
            ->keys()
            ->take(3);

        return $used->merge(self::COMMON_EMAIL_DOMAINS)->unique()->take(6)->values()->all();
    }
}
