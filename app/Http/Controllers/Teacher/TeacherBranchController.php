<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Http\Requests\Teacher\AssignExistingTeacherRequest;
use App\Http\Requests\Teacher\TransferTeacherRequest;
use App\Services\ApiResponseService;
use App\Services\Teacher\TeacherBranchService;
use Illuminate\Http\Request;

class TeacherBranchController extends Controller
{
    public function __construct(private TeacherBranchService $branches) {}

    /** Teachers of the school's other branches who can be added to this one. */
    public function assignable(Request $request)
    {
        $search = $request->validate(['search' => 'sometimes|nullable|string|max:100'])['search'] ?? null;
        $teachers = $this->branches->assignable($request->attributes->get('currentSchool'), $search);

        return ApiResponseService::success('Assignable Teachers Fetched Successfully', $teachers, null, 200);
    }

    /** Whether the person being registered already has a teacher account. */
    public function lookup(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email|max:100',
            'phone' => 'sometimes|nullable|string|max:20',
            'name' => 'sometimes|nullable|string|max:50',
        ]);
        $result = $this->branches->lookup($request->attributes->get('currentSchool'), $data['email'], $data['phone'] ?? null, $data['name'] ?? null);

        return ApiResponseService::success('Teacher Looked Up Successfully', $result, null, 200);
    }

    public function assignExisting(AssignExistingTeacherRequest $request)
    {
        $teacher = $this->branches->addExisting($request->attributes->get('currentSchool'), $request->validated(), $request->user());

        return ApiResponseService::success('Teacher Added To This Branch Successfully', $teacher, null, 200);
    }

    public function branches(Request $request, string $teacherId)
    {
        $branches = $this->branches->branchesOf($request->attributes->get('currentSchool'), $teacherId);

        return ApiResponseService::success('Teacher Branches Fetched Successfully', $branches, null, 200);
    }

    public function transfer(TransferTeacherRequest $request, string $teacherId)
    {
        $transfer = $this->branches->transfer(
            $request->attributes->get('currentSchool'),
            $teacherId,
            $request->validated()['school_branch_id'],
            $request->user()
        );

        return ApiResponseService::success('Teacher Transferred Successfully', $transfer, null, 200);
    }
}
