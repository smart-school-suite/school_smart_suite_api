<?php

namespace App\Http\Controllers\CourseMaterial;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CourseMaterial\ListMaterialsRequest;
use App\Http\Resources\CourseMaterial\CourseMaterialResource;
use App\Models\Student;
use App\Services\ApiResponseService;
use App\Services\CourseMaterial\CourseMaterialService;
use Illuminate\Http\Request;

/** The published learning materials of the signed-in student's courses. */
class StudentMaterialController extends Controller
{
    public function __construct(private CourseMaterialService $materials) {}

    /** GET course/student/materials */
    public function index(ListMaterialsRequest $request)
    {
        $page = $this->materials->listForStudent($this->student($request), $request->validated());

        return ApiResponseService::success('Course Materials Fetched Successfully', $page->through(fn ($material) => new CourseMaterialResource($material)));
    }

    /** GET course/student/materials/{materialId} */
    public function show(Request $request, string $materialId)
    {
        return ApiResponseService::success('Course Material Fetched Successfully', new CourseMaterialResource($this->materials->showToStudent($this->student($request), $materialId)));
    }

    /** POST course/student/materials/{materialId}/download */
    public function download(Request $request, string $materialId)
    {
        return ApiResponseService::success('Download Link Created', $this->materials->download($this->student($request), $materialId));
    }

    private function student(Request $request): Student
    {
        $user = $request->user();
        if (! $user instanceof Student || $user->dropout_status) {
            throw new AppException('Only students can see their course materials here.', 403, 'Access Denied', 'Only current students can see this.');
        }

        return $user;
    }
}
