<?php

namespace App\Jobs\AdditionalFee;

use App\Jobs\Import\BaseImportJob;
use App\Models\AdditionalFees;
use App\Services\AdditionalFee\AdditionalFeeService;
use App\Services\Import\ImportLookups;
use App\Services\Import\ImportRowException;
use App\Services\Import\ImportType;

/**
 * Bills additional fees to students from a spreadsheet through
 * AdditionalFeeService, like the "Bill Student" drawer, so the student is
 * notified the same way.
 *
 * The student is given by username, email or full name and the category by
 * title. The due date is optional: left empty, the default due period in
 * Settings applies. A row matching an open fee of the student (same
 * category, amount and reason) is reported instead of billed twice, so a
 * file imported again does not charge everyone a second time.
 */
class AdditionalFeeImportJob extends BaseImportJob
{
    private const OPEN = ['unpaid', 'partially_paid', 'due'];

    public static function importType(): ImportType
    {
        return ImportType::ADDITIONAL_FEE;
    }

    protected function requiredColumns(): array
    {
        return [
            'student' => 'Student',
            'category' => 'Category',
            'amount' => 'Amount',
            'reason' => 'Reason',
        ];
    }

    protected function rules(): array
    {
        return [
            'student_id' => ['required'],
            'additionalfee_category_id' => ['required'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999.99'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'due_date' => ['nullable', 'date', 'after_or_equal:today'],
        ];
    }

    protected function attributes(): array
    {
        return [
            'student_id' => 'student',
            'additionalfee_category_id' => 'category',
            'due_date' => 'due date',
        ];
    }

    protected function messages(): array
    {
        return ['due_date.after_or_equal' => 'The due date must be today or later; leave it empty to use the default due period.'];
    }

    protected function normalize(array $row): array
    {
        $student = $this->lookups->student($row['student'] ?? null);
        if (!empty($row['student']) && !$student) {
            throw ImportRowException::notFound('No student with this username, email or name at your school.', 'student', $row['student']);
        }

        $category = $this->lookups->additionalFeeCategory($row['category'] ?? null);
        if (!empty($row['category']) && !$category) {
            throw ImportRowException::notFound('No additional fee category with this title. Create it first, or import categories before fees.', 'category', $row['category']);
        }
        if ($category && ($category->status ?? 'active') === 'inactive') {
            throw ImportRowException::invalid('This additional fee category is inactive. Activate it before billing students.', 'category', $row['category']);
        }

        return [
            'student_id' => $student?->id,
            'student' => $row['student'] ?? null,
            'additionalfee_category_id' => $category?->id,
            'amount' => ImportLookups::amount($row['amount'] ?? null),
            'reason' => $row['reason'] ?? null,
            'due_date' => ImportLookups::date($row['due_date'] ?? null, 'due_date'),
        ];
    }

    protected function duplicateKey(array $row): ?string
    {
        return implode('|', [$row['student_id'], $row['additionalfee_category_id'], $row['amount'], mb_strtolower(trim($row['reason']))]);
    }

    protected function duplicateField(): ?string
    {
        return 'student';
    }

    protected function importRow(array $row, int $rowNumber): string
    {
        $alreadyBilled = AdditionalFees::where('school_branch_id', $this->schoolBranchId)
            ->where('student_id', $row['student_id'])
            ->where('additionalfee_category_id', $row['additionalfee_category_id'])
            ->whereIn('status', self::OPEN)
            ->where('amount', $row['amount'])
            ->whereRaw('LOWER(TRIM(reason)) = ?', [mb_strtolower(trim($row['reason']))])
            ->exists();

        if ($alreadyBilled) {
            throw ImportRowException::alreadyExists(
                'The student already owes a fee with this category, amount and reason. Change the reason to bill it again.',
                'student',
                $row['student']
            );
        }

        app(AdditionalFeeService::class)->createStudentAdditionalFees(
            $row,
            (object) ['id' => $this->schoolBranchId],
            (object) ['id' => $this->systemJob->initiated_by_id]
        );

        return self::OUTCOME_CREATED;
    }
}
