<?php

namespace App\Services\CourseMaterial;

use App\Models\CourseMaterial\CourseMaterial;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Finding, editing, deleting and downloading course materials. Uploading is in MaterialUploads. */
class CourseMaterialService
{
    private const WITH = ['course:id,course_code,course_title,semester_id', 'course.semester:id,name', 'academicYear:id,name', 'teacher:id,name'];

    public function __construct(
        private MaterialAccess $access,
        private MaterialStorage $storage,
    ) {}

    public function listForTeacher(Teacher $teacher, array $filters): LengthAwarePaginator
    {
        $query = $this->access->forTeacher($teacher, $filters['course_id'] ?? null)
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($filters['mine'] ?? false, fn (Builder $q) => $q->where('teacher_id', $teacher->id));

        return $this->page($query->latest('created_at'), $filters);
    }

    public function listForStudent(Student $student, array $filters): LengthAwarePaginator
    {
        $query = $this->access->forStudent($student)
            ->when($filters['course_id'] ?? null, fn (Builder $q, string $id) => $q->where('course_id', $id));

        return $this->page($query->latest('published_at'), $filters);
    }

    public function showToTeacher(Teacher $teacher, string $materialId): CourseMaterial
    {
        return $this->access->teacherMaterial($teacher, $materialId)->load(self::WITH);
    }

    public function showToStudent(Student $student, string $materialId): CourseMaterial
    {
        return $this->access->studentMaterial($student, $materialId)->load(self::WITH);
    }

    /** @param  array  $data  any of title, description and published */
    public function update(Teacher $teacher, string $materialId, array $data): CourseMaterial
    {
        $material = $this->access->ownMaterial($teacher, $materialId)->fill($data);
        if (array_key_exists('published', $data)) {
            $material->setPublished($data['published']);
        }
        $material->save();

        return $material->load(self::WITH);
    }

    /** Gone for everyone at once; its file is deleted right after, or by the cleanup when storage is down. */
    public function delete(Teacher $teacher, string $materialId): void
    {
        $material = $this->access->ownMaterial($teacher, $materialId);
        DB::transaction(fn () => $material->delete());
        $this->deleteFile($material);
        Log::info('Course material deleted', ['material_id' => $material->id, 'course_id' => $material->course_id, 'teacher_id' => $teacher->id, 'school_branch_id' => $material->school_branch_id]);
    }

    public function deleteFile(CourseMaterial $deleted): bool
    {
        if (! $this->storage->tryDelete($deleted->object_key)) {
            return false;
        }

        return CourseMaterial::onlyTrashed()->whereKey($deleted->id)->update(['file_deleted_at' => now()]) > 0;
    }

    /** @return array{url: string, expires_at: string} */
    public function download(Teacher|Student $user, string $materialId): array
    {
        $material = $user instanceof Teacher
            ? $this->access->teacherMaterial($user, $materialId)
            : $this->access->studentMaterial($user, $materialId);
        $until = now()->addMinutes(config('course_materials.download_url_minutes'));
        $url = $this->storage->downloadUrl($material->object_key, $material->original_filename, $material->mime_type, $until);
        Log::info('Course material download link given', ['material_id' => $material->id, 'user_type' => class_basename($user), 'user_id' => $user->id, 'school_branch_id' => $material->school_branch_id]);

        return ['url' => $url, 'expires_at' => $until->toIso8601String()];
    }

    /** The filters teachers and students share. */
    private function page(Builder $query, array $filters): LengthAwarePaginator
    {
        return $query
            ->when($filters['semester_id'] ?? null, fn (Builder $q, string $id) => $q->whereHas('course', fn (Builder $course) => $course->where('semester_id', $id)))
            ->when($filters['academic_year_id'] ?? null, fn (Builder $q, string $id) => $q->where('system_academic_year_id', $id))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('extension', $type))
            ->when(trim($filters['search'] ?? ''), function (Builder $q, string $search) {
                $like = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $q->where(function (Builder $any) use ($like) {
                    foreach (['title', 'description', 'original_filename'] as $column) {
                        $any->orWhereRaw("{$column} like ? escape '!'", [$like]);
                    }
                });
            })
            ->orderByDesc('id')
            ->with(self::WITH)
            ->paginate($filters['per_page'] ?? 20);
    }
}
