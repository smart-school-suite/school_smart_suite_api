<?php

namespace App\Services\AdditionalFee;

use App\Models\AdditionalFees;
use App\Models\AdditionalFeesCategory;
use App\Exceptions\AppException;

class AdditionalFeeCategoryService
{
    public function createAdditionalFeeCategory(array $categoryData, $currentSchool, $authAdmin)
    {
        $additionalFeeCategory = AdditionalFeesCategory::where("school_branch_id", $currentSchool->id)
            ->where("title", $categoryData["title"])
            ->first();
        if ($additionalFeeCategory) {
            throw new AppException(
                "It looks like you already have a category with this title",
                400,
                "Duplicate Category",
                "Please choose a different title for this category.",
                '/additional-fee-categories'
            );
        }
        $additionalFeeCategory = new AdditionalFeesCategory();
        $additionalFeeCategory->school_branch_id = $currentSchool->id;
        $additionalFeeCategory->title = $categoryData["title"];
        $additionalFeeCategory->description = $categoryData["description"];
        $additionalFeeCategory->save();
        return $additionalFeeCategory;
    }

    public function updateAdditionalFeeCategory(array $categoryData, $currentSchool, $feeCategoryId, $authAdmin)
    {
        $feeCategoryExists = AdditionalFeesCategory::where("school_branch_id", $currentSchool->id)->find($feeCategoryId);

        if (!$feeCategoryExists) {
            throw new AppException(
                "Additional Fee Category ID '{$feeCategoryId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Category Not Found or Deleted 🗑️",
                "We couldn't find the fee category you are trying to update. It may have already been deleted or the ID provided is incorrect.",
                null
            );
        }

        $filterData = array_filter($categoryData);

        if (isset($filterData['title'])) {
            $titleExists = AdditionalFeesCategory::where("school_branch_id", $currentSchool->id)
                ->where("title", $filterData["title"])
                ->where("id", "!=", $feeCategoryId)
                ->first();

            if ($titleExists) {
                throw new AppException(
                    "A category with the title '{$filterData['title']}' already exists at this school branch.",
                    409,
                    "Duplicate Category Title 📛",
                    "The title '{$filterData['title']}' is already in use by another additional fee category. Please choose a unique title for this category.",
                    '/additional-fee-categories'
                );
            }
        }

        try {
            $feeCategoryExists->update($filterData);
            return $feeCategoryExists;
        } catch (\Exception $e) {
            throw new AppException(
                "Failed to update Additional Fee Category ID '{$feeCategoryId}'. Error: " . $e->getMessage(),
                500,
                "Update Failed 🛑",
                "We were unable to save the changes to the fee category due to a system error. Please try again or contact support.",
                null
            );
        }
    }

    public function deleteAdditionalFeeCategory($currentSchool, $feeCategoryId, $authAdmin)
    {
        $feeCategoryExists = AdditionalFeesCategory::where("school_branch_id", $currentSchool->id)->find($feeCategoryId);
        if (!$feeCategoryExists) {
            throw new AppException(
                "It looks like this category has been deleted",
                404,
                "Category Not Found",
                "The additional fee category you are trying to delete does not exist or has already been removed.",
                '/additional-fee-categories'
            );
        }
        // Fees keep a foreign key to their category, so a category in use
        // cannot be removed without deleting student charges and receipts.
        $feeCount = $feeCategoryExists->additionalFees()->count();
        if ($feeCount > 0) {
            throw new AppException(
                "This category is used by {$feeCount} additional " . ($feeCount === 1 ? 'fee' : 'fees'),
                409,
                "Category In Use",
                "Students have been billed under this category, so deleting it would remove their charges and payment history. Delete its fees first if the category really has to go.",
                null
            );
        }
        $feeCategoryExists->delete();
        return $feeCategoryExists;
    }

    public function getAdditionalFeeCategory($currentSchool)
    {
        $additionalFeeCategory = AdditionalFeesCategory::where("school_branch_id", $currentSchool->id)
            ->withCount([
                'additionalFees as fees_count',
                'additionalFees as unpaid_fees_count' => fn ($query) => $query->where('status', '!=', 'paid'),
            ])
            ->get();
        if ($additionalFeeCategory->isEmpty()) {
            throw new AppException(
                "No Additional Fee Categories Found",
                404,
                "No Categories",
                "There are no additional fee categories available. Please create one to proceed.",
                '/additional-fee-categories'

            );
        }
        return $additionalFeeCategory;
    }

    public function getAdditionalFeeCategoryDetails($currentSchool, $feeCategoryId)
    {
        $additionalFeeCategory = AdditionalFeesCategory::where("school_branch_id", $currentSchool->id)
            ->find($feeCategoryId);

        if (!$additionalFeeCategory) {
            throw new AppException(
                "Additional Fee Category ID '{$feeCategoryId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Fee Category Not Found 🔎",
                "We couldn't find the details for the specific fee category you requested. Please verify the ID and ensure it exists at your school branch.",
                null
            );
        }

        return [
            ...$additionalFeeCategory->toArray(),
            'overview' => $this->categoryOverview($additionalFeeCategory),
        ];
    }

    /**
     * What has been billed under a category: its fees by payment status, the
     * amounts billed, collected and still owed, how many students were
     * billed, and the latest fees. Payments are summed from the transactions,
     * which are the source of truth for what was paid.
     */
    private function categoryOverview(AdditionalFeesCategory $category): array
    {
        $fees = AdditionalFees::where('school_branch_id', $category->school_branch_id)
            ->where('additionalfee_category_id', $category->id)
            ->withSum('additionalFeeTranctions as amount_paid_sum', 'amount')
            ->with('student:id,name,first_name,last_name,matricule')
            ->get();

        $byStatus = array_fill_keys(['paid', 'partially_paid', 'unpaid', 'due'], 0);
        foreach ($fees as $fee) {
            $byStatus[$fee->status] = ($byStatus[$fee->status] ?? 0) + 1;
        }
        $billed = round((float) $fees->sum(fn (AdditionalFees $fee) => (float) $fee->amount), 2);
        $paid = round((float) $fees->sum(fn (AdditionalFees $fee) => min($fee->paidAmount(), (float) $fee->amount)), 2);

        return [
            'fees_count' => $fees->count(),
            'students_count' => $fees->pluck('student_id')->filter()->unique()->count(),
            'by_status' => $byStatus,
            'amount_billed' => $billed,
            'amount_paid' => $paid,
            'amount_outstanding' => round(max(0, $billed - $paid), 2),
            'overdue_count' => $fees->filter(fn (AdditionalFees $fee) => $fee->status !== 'paid'
                && $fee->due_date && now()->startOfDay()->gt($fee->due_date))->count(),
            'last_billed_at' => optional($fees->max('created_at'))?->toIso8601String(),
            'latest' => $fees->sortByDesc('created_at')->take(5)->values()->map(fn (AdditionalFees $fee) => [
                'id' => $fee->id,
                'student_name' => $this->studentName($fee),
                'matricule' => $fee->student?->matricule,
                'reason' => $fee->reason,
                'amount' => round((float) $fee->amount, 2),
                'amount_paid' => min($fee->paidAmount(), round((float) $fee->amount, 2)),
                'status' => $fee->status,
                'due_date' => $fee->due_date ? (string) \Illuminate\Support\Carbon::parse($fee->due_date)->toDateString() : null,
                'created_at' => optional($fee->created_at)?->toIso8601String(),
            ])->all(),
        ];
    }

    private function studentName(AdditionalFees $fee): ?string
    {
        $student = $fee->student;
        if (!$student) {
            return null;
        }
        $name = trim(($student->first_name ?? '') . ' ' . ($student->last_name ?? ''));

        return $name !== '' ? $name : $student->name;
    }

    /**
     * Activate or deactivate categories. An inactive category keeps its fees
     * and payments; it just cannot be used to bill students until it is
     * active again. Nothing changes unless every id belongs to the branch.
     */
    public function setCategoryStatus(array $categoryIds, string $status, $currentSchool)
    {
        $ids = collect($categoryIds)->filter()->unique()->values();
        $categories = AdditionalFeesCategory::where("school_branch_id", $currentSchool->id)
            ->whereIn('id', $ids)
            ->get();

        if ($ids->isEmpty() || $categories->count() !== $ids->count()) {
            throw new AppException(
                "Some additional fee categories were not found for school branch '{$currentSchool->id}'.",
                404,
                "Category Not Found",
                "Some of the selected categories could not be found. Refresh the list and try again; nothing was changed.",
                null
            );
        }

        AdditionalFeesCategory::whereIn('id', $categories->pluck('id'))->update(['status' => $status]);

        return AdditionalFeesCategory::whereIn('id', $categories->pluck('id'))->get();
    }
}
