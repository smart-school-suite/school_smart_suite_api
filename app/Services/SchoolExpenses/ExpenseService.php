<?php

namespace App\Services\SchoolExpenses;

use App\Notifications\AdminActivity\Messages\ExpenseActivity;
use App\Services\Notification\AdminActivityNotifier;
use App\Jobs\StatisticalJobs\FinancialJobs\SchoolExpensesStatJob;
use App\Models\SchoolExpenses;
use Illuminate\Support\Facades\DB;
use Exception;
use Illuminate\Support\Str;
use App\Exceptions\AppException;
use App\Events\Actions\AdminActionEvent;

class ExpenseService
{
    public function createExpenses(array $data, $currentSchool, $authAdmin)
    {
        $schoolExpenses = new SchoolExpenses();
        $schoolExpensesId = Str::uuid();
        $schoolExpenses->id = $schoolExpensesId;
        $schoolExpenses->expenses_category_id = $data["expenses_category_id"];
        $schoolExpenses->date = $data["date"];
        $schoolExpenses->amount = $data["amount"];
        $schoolExpenses->description = $data["description"] ?? null;
        $schoolExpenses->school_branch_id = $currentSchool->id;
        $schoolExpenses->save();
        AdminActivityNotifier::notify(ExpenseActivity::created((string) $schoolExpensesId, ExpenseActivity::label($schoolExpenses)), $currentSchool, $authAdmin);
        return $schoolExpenses;
    }

    public function deleteExpenses($currentSchool, $expensesId, $authAdmin)
    {
        $expenses = $this->findForBranch($expensesId, $currentSchool);
        $label = ExpenseActivity::label($expenses);
        $expenses->delete();
        AdminActivityNotifier::notify(ExpenseActivity::deleted($expenses->id, $label), $currentSchool, $authAdmin);
        return $expenses;
    }

    public function updateExpenses(array $data, $currentSchool, $expensesId, $authAdmin)
    {
        $expenses = $this->findForBranch($expensesId, $currentSchool);
        $filterData = array_filter($data);
        $expenses->update($filterData);
        AdminActivityNotifier::notify(ExpenseActivity::updated($expenses->id, ExpenseActivity::label($expenses->fresh()), array_keys($filterData)), $currentSchool, $authAdmin);
        return $expenses;
    }

    public function getExpenses($currentSchool)
    {
        try {
            $expensesData = SchoolExpenses::where('school_branch_id', $currentSchool->id)
                ->with(['schoolexpensescategory'])
                ->orderByDesc('date')
                ->orderByDesc('created_at')
                ->get();

            if ($expensesData->isEmpty()) {
                throw new AppException(
                    "No expenses were found for this school branch.",
                    404,
                    "No Expenses Found",
                    "There are no expense records available in the system for your school branch.",
                    null
                );
            }

            return $expensesData;
        } catch (AppException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AppException(
                "An unexpected error occurred while retrieving expenses.",
                500,
                "Internal Server Error",
                "A server-side issue prevented the list of expenses from being retrieved successfully.",
                null
            );
        }
    }

    public function getExpensesDetails($expensesId, $currentSchool)
    {
        return $this->findForBranch($expensesId, $currentSchool, ['schoolexpensescategory']);
    }

    /**
     * Deletes every expense asked for, or none: if any of them is not one of
     * this branch's expenses (already deleted, or another branch's), nothing
     * is deleted and the answer says how many were missing.
     */
    public function bulkDeleteSchoolExpenses($expensesIds, $currentSchool, $authAdmin)
    {
        $ids = collect($expensesIds)->pluck('expense_id')->filter()->unique()->values();
        $expenses = SchoolExpenses::where('school_branch_id', $currentSchool->id)
            ->whereIn('id', $ids)
            ->get();

        $missing = $ids->count() - $expenses->count();
        if ($missing > 0) {
            throw new AppException(
                "{$missing} of the selected expenses were not found.",
                404,
                'Expenses Not Found',
                ($missing === 1 ? '1 selected expense no longer exists' : "{$missing} selected expenses no longer exist")
                    . ' in your school, so nothing was deleted. Refresh the list and try again.'
            );
        }

        $labels = $expenses->map(fn($expense) => ExpenseActivity::label($expense))->all();
        try {
            DB::transaction(fn() => SchoolExpenses::whereIn('id', $expenses->pluck('id'))->delete());
        } catch (Exception $e) {
            throw new AppException(
                'An unexpected error occurred while deleting the expenses.',
                500,
                'Something Went Wrong',
                "We couldn't delete the expenses because of a server problem. Nothing was deleted; please try again.",
                null,
                $e
            );
        }

        if ($activity = ExpenseActivity::bulk('deleted', $labels)) {
            AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
        }
        return $expenses->all();
    }

    public function bulkUpdateExpenses($expensesDataList, $currentSchool, $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($expensesDataList as $expensesData) {
                $schoolExpense = SchoolExpenses::where('school_branch_id', $currentSchool->id)
                    ->findOrFail($expensesData['expense_id']);
                if ($schoolExpense) {
                    $cleanedData = array_filter($expensesData, function ($value) {
                        return $value !== null && $value !== '';
                    });

                    if (!empty($cleanedData)) {
                        $schoolExpense->update($cleanedData);
                    }
                }
                $result[] = [
                    $schoolExpense
                ];
                $labels[] = ExpenseActivity::label($schoolExpense->fresh());
            }
            DB::commit();
            if ($activity = ExpenseActivity::bulk('updated', $labels ?? [])) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    private function findForBranch($expenseId, $currentSchool, array $with = []): SchoolExpenses
    {
        $expense = SchoolExpenses::where('school_branch_id', $currentSchool->id)
            ->with($with)
            ->find($expenseId);

        if (!$expense) {
            throw new AppException(
                'The expense was not found.',
                404,
                'Expense Not Found',
                'This expense does not exist in your school. It may have been deleted; refresh the list and try again.'
            );
        }

        return $expense;
    }
}
