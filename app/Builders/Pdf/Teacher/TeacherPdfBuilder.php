<?php

namespace App\Builders\Pdf\Teacher;

use App\Builders\Pdf\BasePdfBuilder;
use App\Models\Teacher;

class TeacherPdfBuilder extends BasePdfBuilder
{
    public function getData(): array
    {
        $branchId = $this->context['school_branch_id'] ?? null;

        $teachers = ($branchId ? Teacher::inBranch($branchId) : Teacher::query())
            ->with('gender')
            ->get()
            ->map(fn($teacher) => [
                'id'              => $teacher->id,
                'name'            => $teacher->name,
                'first_name'      => $teacher->first_name,
                'last_name'       => $teacher->last_name,
                'email'           => $teacher->email,
                'phone_one'       => $teacher->phone,
                'gender'          => $teacher->gender?->name,
                'address'         => $teacher->address,
            ]);

        $columns = $this->options['columns'] ?? [
            'name',
            'email',
            'gender',
            'phone_one'
        ];

        return [
            'title'    => $this->title ?? 'Teacher List',
            'columns'  => $columns,
            'teachers' => $teachers,
        ];
    }

    public function getView(): string
    {
        return 'pdf.teacher';
    }
}
