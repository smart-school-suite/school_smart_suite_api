<?php

namespace App\Http\Controllers\AdditionalFee;

use App\Http\Controllers\Controller;
use App\Jobs\AdditionalFee\AdditionalFeeCategoryImportJob;
use App\Http\Requests\AdditionalFeeCategory\ImportAdditionalFeeCategoryRequest;
use App\Services\Import\ImportJobDispatcher;
use App\Http\Requests\AdditionalFeeCategory\CreateAdditionalFeeCategoryRequest;
use App\Http\Requests\AdditionalFeeCategory\UpdateAdditionalFeeCategoryRequest;
use App\Services\AdditionalFee\AdditionalFeeCategoryService;
use App\Services\ApiResponseService;
use Illuminate\Http\Request;

class AdditionalFeeCategoryController extends Controller
{
    protected AdditionalFeeCategoryService $additionalFeeCategoryService;
    public function __construct(AdditionalFeeCategoryService $additionalFeeCategoryService)
    {
        $this->additionalFeeCategoryService = $additionalFeeCategoryService;
    }
    public function createAddtionalFeeCategory(CreateAdditionalFeeCategoryRequest $request)
    {
        $authAdmin = $this->resolveUser();
        $currentSchool = $request->attributes->get('currentSchool');
        $createAdditionalFee = $this->additionalFeeCategoryService->createAdditionalFeeCategory($request->validated(), $currentSchool, $authAdmin);
        return ApiResponseService::success("Additional Fee Category Created Sucessfully", $createAdditionalFee, null, 201);
    }
    public function deleteAdditionalFeeCategory(Request $request, string $feeCategoryId)
    {
        $authAdmin = $this->resolveUser();
        $currentSchool = $request->attributes->get('currentSchool');
        $this->additionalFeeCategoryService->deleteAdditionalFeeCategory($currentSchool, $feeCategoryId, $authAdmin);
        return ApiResponseService::success("Additionla Fee Category Deleted Succesfully", null, null, 200);
    }
    public function updateAdditionalFeeCategory(UpdateAdditionalFeeCategoryRequest $request, string $feeCategoryId)
    {
        $authAdmin = $this->resolveUser();
        $currentSchool = $request->attributes->get('currentSchool');
        $updateAdditionalFeeCategory = $this->additionalFeeCategoryService->updateAdditionalFeeCategory($request->validated(), $currentSchool, $feeCategoryId, $authAdmin);
        return ApiResponseService::success("Additional Fee Category Updated Sucessfully", $updateAdditionalFeeCategory, null, 200);
    }
    public function activateAdditionalFeeCategory(Request $request, string $feeCategoryId)
    {
        $categories = $this->additionalFeeCategoryService->setCategoryStatus([$feeCategoryId], 'active', $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Additional Fee Category Activated Successfully", $categories->first(), null, 200);
    }
    public function deactivateAdditionalFeeCategory(Request $request, string $feeCategoryId)
    {
        $categories = $this->additionalFeeCategoryService->setCategoryStatus([$feeCategoryId], 'inactive', $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Additional Fee Category Deactivated Successfully", $categories->first(), null, 200);
    }
    public function bulkActivateAdditionalFeeCategory(Request $request)
    {
        $ids = $request->validate(['categoryIds' => 'required|array|min:1', 'categoryIds.*' => 'required|string'])['categoryIds'];
        $categories = $this->additionalFeeCategoryService->setCategoryStatus($ids, 'active', $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Additional Fee Categories Activated Successfully", $categories, null, 200);
    }
    public function bulkDeactivateAdditionalFeeCategory(Request $request)
    {
        $ids = $request->validate(['categoryIds' => 'required|array|min:1', 'categoryIds.*' => 'required|string'])['categoryIds'];
        $categories = $this->additionalFeeCategoryService->setCategoryStatus($ids, 'inactive', $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Additional Fee Categories Deactivated Successfully", $categories, null, 200);
    }
    public function getAdditionalFeeCategory(Request $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $getAdditionalFeeCategory = $this->additionalFeeCategoryService->getAdditionalFeeCategory($currentSchool);
        return ApiResponseService::success("Additional Fee Category Fetched Succesfully", $getAdditionalFeeCategory, null, 200);
    }
    public function getAdditionalFeeCategoryDetails(Request $request, string $feeCategoryId)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        $details = $this->additionalFeeCategoryService->getAdditionalFeeCategoryDetails($currentSchool, $feeCategoryId);
        return ApiResponseService::success("Additional Fee Category Details Fetched Successfully", $details, null, 200);
    }
    public function importAdditionalFeeCategories(ImportAdditionalFeeCategoryRequest $request)
    {
        $job = app(ImportJobDispatcher::class)->dispatch(
            AdditionalFeeCategoryImportJob::class,
            $request->file('file'),
            $request->mapping(),
            $request->attributes->get('currentSchool'),
            $this->resolveUser()
        );

        return ApiResponseService::success('Additional fee category import started', $job, null, 202);
    }

    protected function resolveUser()
    {
        foreach (['student', 'teacher', 'schooladmin'] as $guard) {
            $user = request()->user($guard);
            if ($user !== null) {
                return $user;
            }
        }
        return null;
    }
}
