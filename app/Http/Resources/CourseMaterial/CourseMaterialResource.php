<?php

namespace App\Http\Resources\CourseMaterial;

use App\Models\Teacher;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Never says where the file is stored. Teachers also get its status and whether they can change it. */
class CourseMaterialResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'filename' => $this->original_filename,
            'extension' => $this->extension,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            'course' => ['id' => $this->course_id, 'code' => $this->course?->course_code, 'title' => $this->course?->course_title],
            'semester' => $this->course?->semester?->only(['id', 'name']),
            'academic_year' => $this->academicYear?->only(['id', 'name']),
            'uploaded_by' => $this->teacher?->only(['id', 'name']),
            'published_at' => $this->published_at?->toIso8601String(),
            $this->mergeWhen($user instanceof Teacher, fn () => [
                'status' => $this->status,
                'can_manage' => $this->teacher_id === $user->id,
                'school_branch_id' => $this->school_branch_id,
                'created_at' => $this->created_at?->toIso8601String(),
                'updated_at' => $this->updated_at?->toIso8601String(),
            ]),
        ];
    }
}
