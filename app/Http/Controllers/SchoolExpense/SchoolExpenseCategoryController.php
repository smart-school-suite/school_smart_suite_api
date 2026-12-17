<?php

namespace App\Http\Controllers\SchoolExpense;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\ApiResponseService;
use App\Services\SchoolExpenses\ExpenseCategoryService;
use App\Http\Requests\ExpensesCategory\CreateExpensesCategoryRequest;
use App\Http\Requests\ExpensesCategory\UpdateExpensesCategoryRequest;

class SchoolExpenseCategoryController extends Controller
{
    protected ExpenseCategoryService $schoolExpensesCategoryService;
    public function __construct(ExpenseCategoryService $schoolExpensesCategoryService)
    {
        $this->schoolExpensesCategoryService = $schoolExpensesCategoryService;
    }
    public function createCategory(CreateExpensesCategoryRequest $request)
    {
        $authAdmin = $this->resolveUser();
        $currentSchool = $request->attributes->get("currentSchool");
        $createCategoryExpenses = $this->schoolExpensesCategoryService->createSchoolExpense($request->validated(), $currentSchool, $authAdmin);
        return ApiResponseService::success("Category Expenses Created Sucessfully", $createCategoryExpenses, null, 201);
    }
    public function updateCategory(UpdateExpensesCategoryRequest $request, string $categoryId)
    {
        $authAdmin = $this->resolveUser();
        $currentSchool = $request->attributes->get("currentSchool");
        $updateCategoryExpenses = $this->schoolExpensesCategoryService->updateSchoolExpenseCategory($request->validated(),  $categoryId, $currentSchool, $authAdmin);
        return ApiResponseService::success("Expenses Category Updated Sucessfully", $updateCategoryExpenses, null, 200);
    }
    public function deleteCategory(Request $request, string $categoryId)
    {
        $authAdmin = $this->resolveUser();
        $currentSchool = $request->attributes->get("currentSchool");
        $deleteCategoryExpenses = $this->schoolExpensesCategoryService->deleteSchoolExpenseCategory($categoryId, $currentSchool, $authAdmin);
        return ApiResponseService::success("Expenses Category Deleted Succesfully", $deleteCategoryExpenses, null, 200);
    }
    public function activateCategory(Request $request, string $categoryId)
    {
        $categories = $this->schoolExpensesCategoryService->setCategoryStatus([$categoryId], 'active', $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Expense Category Activated Successfully", $categories->first(), null, 200);
    }
    public function deactivateCategory(Request $request, string $categoryId)
    {
        $categories = $this->schoolExpensesCategoryService->setCategoryStatus([$categoryId], 'inactive', $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Expense Category Deactivated Successfully", $categories->first(), null, 200);
    }
    public function bulkActivateCategory(Request $request)
    {
        $ids = $request->validate(['categoryIds' => 'required|array|min:1', 'categoryIds.*' => 'required|string'])['categoryIds'];
        $categories = $this->schoolExpensesCategoryService->setCategoryStatus($ids, 'active', $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Expense Categories Activated Successfully", $categories, null, 200);
    }
    public function bulkDeactivateCategory(Request $request)
    {
        $ids = $request->validate(['categoryIds' => 'required|array|min:1', 'categoryIds.*' => 'required|string'])['categoryIds'];
        $categories = $this->schoolExpensesCategoryService->setCategoryStatus($ids, 'inactive', $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Expense Categories Deactivated Successfully", $categories, null, 200);
    }
    public function getCategory(Request $request)
    {
        $currentSchool = $request->attributes->get('currentSchool');
        // Optional filters: ?status=active|inactive&search=...
        $getSchoolExpensesCategory = $this->schoolExpensesCategoryService->getSchoolCategoryExpenses(
            $currentSchool,
            $request->only(['status', 'search'])
        );
        return ApiResponseService::success("Category Expenses Fetched Successfully", $getSchoolExpensesCategory, null, 200);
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
