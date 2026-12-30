<?php

namespace App\Services\CourseMaterial;

/**
 * What can be uploaded to a school branch. The one place that decides it: a
 * limit that depends on the branch's plan or its used storage goes here.
 */
class MaterialLimits
{
    /** ['max_file_size' => bytes, 'extensions' => ['pdf', …]] */
    public function for(?string $schoolBranchId = null): array
    {
        return [
            'max_file_size' => max(1, (int) config('course_materials.max_file_mb')) * 1024 * 1024,
            'extensions' => array_keys(MaterialFileTypes::MIME_TYPES),
        ];
    }
}
