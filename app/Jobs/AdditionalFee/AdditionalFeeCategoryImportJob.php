<?php

namespace App\Jobs\AdditionalFee;

use App\Jobs\Import\BaseImportJob;
use App\Models\AdditionalFeesCategory;
use App\Services\AdditionalFee\AdditionalFeeCategoryService;
use App\Services\Import\ImportRowException;
use App\Services\Import\ImportType;

/**
 * Creates additional fee categories from a spreadsheet through
 * AdditionalFeeCategoryService, like the "Create Category" form. A title
 * already used at the school is reported.
 */
class AdditionalFeeCategoryImportJob extends BaseImportJob
{
    public static function importType(): ImportType
    {
        return ImportType::ADDITIONAL_FEE_CATEGORY;
    }

    protected function requiredColumns(): array
    {
        return ['title' => 'Category Title'];
    }

    protected function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function attributes(): array
    {
        return ['title' => 'category title'];
    }

    protected function normalize(array $row): array
    {
        return ['title' => $row['title'] ?? null, 'description' => $row['description'] ?? null];
    }

    protected function duplicateKey(array $row): ?string
    {
        return $row['title'];
    }

    protected function duplicateField(): ?string
    {
        return 'title';
    }

    protected function importRow(array $row, int $rowNumber): string
    {
        $exists = AdditionalFeesCategory::where('school_branch_id', $this->schoolBranchId)
            ->whereRaw('LOWER(title) = ?', [mb_strtolower(trim($row['title']))])
            ->exists();

        if ($exists) {
            throw ImportRowException::alreadyExists('An additional fee category with this title already exists at this school.', 'title', $row['title']);
        }

        app(AdditionalFeeCategoryService::class)->createAdditionalFeeCategory(
            $row,
            (object) ['id' => $this->schoolBranchId],
            (object) ['id' => $this->systemJob->initiated_by_id]
        );
        $this->lookups->forget('table:additional_fee_categories');

        return self::OUTCOME_CREATED;
    }
}
