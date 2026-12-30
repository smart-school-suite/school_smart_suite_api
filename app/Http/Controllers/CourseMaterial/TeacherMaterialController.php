<?php

namespace App\Http\Controllers\CourseMaterial;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CourseMaterial\ListMaterialsRequest;
use App\Http\Requests\CourseMaterial\StartMaterialUploadRequest;
use App\Http\Requests\CourseMaterial\UpdateMaterialRequest;
use App\Http\Resources\CourseMaterial\CourseMaterialResource;
use App\Models\Teacher;
use App\Services\ApiResponseService;
use App\Services\CourseMaterial\CourseMaterialService;
use App\Services\CourseMaterial\MaterialLimits;
use App\Services\CourseMaterial\MaterialUploads;
use Illuminate\Http\Request;

/** The learning materials of the signed-in teacher's courses. See docs/course-materials.md. */
class TeacherMaterialController extends Controller
{
    public function __construct(private CourseMaterialService $materials, private MaterialUploads $uploads) {}

    /** GET course/teacher/materials */
    public function index(ListMaterialsRequest $request, MaterialLimits $limits)
    {
        $teacher = $this->teacher($request);
        $page = $this->materials->listForTeacher($teacher, $request->validated());

        return ApiResponseService::success('Course Materials Fetched Successfully', CourseMaterialResource::collection($page->items()), [
            'pagination' => ['total' => $page->total(), 'per_page' => $page->perPage(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'limits' => $limits->for($teacher->school_branch_id),
        ]);
    }

    /** GET course/teacher/materials/{materialId} */
    public function show(Request $request, string $materialId)
    {
        return $this->material('Course Material Fetched Successfully', $this->materials->showToTeacher($this->teacher($request), $materialId));
    }

    /** POST course/teacher/courses/{courseId}/material-uploads */
    public function startUpload(StartMaterialUploadRequest $request, string $courseId)
    {
        $teacher = $this->teacher($request);
        ['upload' => $upload, 'target' => $target, 'material' => $material] = $this->uploads->start($teacher, $courseId, $request->validated());

        return ApiResponseService::success('Upload Started', [
            'id' => $upload->id,
            'status' => $upload->status,
            'expires_at' => $upload->expires_at->toIso8601String(),
            'target' => $target,
            'material' => $material ? new CourseMaterialResource($this->materials->showToTeacher($teacher, $material->id)) : null,
        ], null, $target ? 201 : 200);
    }

    /** POST course/teacher/material-uploads/{uploadId}/complete */
    public function completeUpload(Request $request, string $uploadId)
    {
        $teacher = $this->teacher($request);
        $material = $this->uploads->complete($teacher, $uploadId);

        return $this->material('Course Material Uploaded Successfully', $this->materials->showToTeacher($teacher, $material->id));
    }

    /** DELETE course/teacher/material-uploads/{uploadId} */
    public function cancelUpload(Request $request, string $uploadId)
    {
        $this->uploads->cancel($this->teacher($request), $uploadId);

        return ApiResponseService::success('Upload Cancelled');
    }

    /** PATCH course/teacher/materials/{materialId} */
    public function update(UpdateMaterialRequest $request, string $materialId)
    {
        return $this->material('Course Material Updated Successfully', $this->materials->update($this->teacher($request), $materialId, $request->validated()));
    }

    /** DELETE course/teacher/materials/{materialId} */
    public function destroy(Request $request, string $materialId)
    {
        $this->materials->delete($this->teacher($request), $materialId);

        return ApiResponseService::success('Course Material Deleted Successfully');
    }

    /** POST course/teacher/materials/{materialId}/download */
    public function download(Request $request, string $materialId)
    {
        return ApiResponseService::success('Download Link Created', $this->materials->download($this->teacher($request), $materialId));
    }

    private function material(string $message, $material)
    {
        return ApiResponseService::success($message, new CourseMaterialResource($material));
    }

    private function teacher(Request $request): Teacher
    {
        $user = $request->user();

        return $user instanceof Teacher ? $user : throw new AppException('Only teachers can manage course materials.', 403, 'Access Denied', 'Only teachers can see this.');
    }
}
