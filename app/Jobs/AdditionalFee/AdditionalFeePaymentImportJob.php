<?php

namespace App\Jobs\AdditionalFee;

use App\Exceptions\AppException;
use App\Jobs\Import\BaseImportJob;
use App\Models\AdditionalFees;
use App\Services\AdditionalFee\AdditionalFeePaymentService;
use App\Services\Import\ImportLookups;
use App\Services\Import\ImportRowException;
use App\Services\Import\ImportType;

/**
 * Records additional fee payments from a spreadsheet through
 * AdditionalFeePaymentService, like the Pay drawer: part payments are
 * allowed, a payment above the balance is refused.
 *
 * A row names the student (username, email or full name) and the fee's
 * category; the reason picks one fee when the student owes several in that
 * category. The payment method is optional and defaults to cash.
 */
class AdditionalFeePaymentImportJob extends BaseImportJob
{
    private const OPEN = ['unpaid', 'partially_paid', 'due'];

    public static function importType(): ImportType
    {
        return ImportType::ADDITIONAL_FEE_PAYMENT;
    }

    protected function requiredColumns(): array
    {
        return [
            'student' => 'Student',
            'category' => 'Category',
            'amount' => 'Amount Paid',
        ];
    }

    protected function rules(): array
    {
        return [
            'student_id' => ['required'],
            'additionalfee_category_id' => ['required'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999.99'],
            'payment_method' => ['required', 'string'],
        ];
    }

    protected function attributes(): array
    {
        return [
            'student_id' => 'student',
            'additionalfee_category_id' => 'category',
            'amount' => 'amount paid',
        ];
    }

    protected function normalize(array $row): array
    {
        $student = $this->lookups->student($row['student'] ?? null);
        if (!empty($row['student']) && !$student) {
            throw ImportRowException::notFound('No student with this username, email or name at your school.', 'student', $row['student']);
        }

        $category = $this->lookups->additionalFeeCategory($row['category'] ?? null);
        if (!empty($row['category']) && !$category) {
            throw ImportRowException::notFound('No additional fee category with this title.', 'category', $row['category']);
        }

        return [
            'student_id' => $student?->id,
            'student' => $row['student'] ?? null,
            'additionalfee_category_id' => $category?->id,
            'category' => $row['category'] ?? null,
            'amount' => ImportLookups::amount($row['amount'] ?? null),
            'payment_method' => ImportLookups::paymentMethod($row['payment_method'] ?? null) ?? 'cash',
            'reason' => $row['reason'] ?? null,
        ];
    }

    protected function importRow(array $row, int $rowNumber): string
    {
        $fee = $this->openFee($row);
        $balance = $fee->balance();

        if (AdditionalFees::cents($row['amount']) > AdditionalFees::cents($balance)) {
            throw ImportRowException::notAllowed(
                'The amount is more than what is still owed on the fee. Pay at most the balance.',
                'amount',
                "{$row['amount']} (balance {$balance})"
            );
        }

        try {
            app(AdditionalFeePaymentService::class)->payAdditionalFees(
                ['fee_id' => $fee->id, 'amount' => $row['amount'], 'payment_method' => $row['payment_method']],
                (object) ['id' => $this->schoolBranchId],
                (object) ['id' => $this->systemJob->initiated_by_id]
            );
        } catch (AppException $exception) {
            throw ImportRowException::notAllowed($exception->getMessage(), 'amount', $row['amount']);
        }

        return self::OUTCOME_CREATED;
    }

    /** The one open fee the row pays: the student's, in the category, narrowed by reason. */
    private function openFee(array $row): AdditionalFees
    {
        $fees = AdditionalFees::where('school_branch_id', $this->schoolBranchId)
            ->where('student_id', $row['student_id'])
            ->where('additionalfee_category_id', $row['additionalfee_category_id'])
            ->whereIn('status', self::OPEN)
            ->orderBy('created_at')
            ->get();

        if ($fees->isEmpty()) {
            throw ImportRowException::notFound(
                'The student owes no fee in this category (it may already be paid). Bill the fee first.',
                'category',
                $row['category']
            );
        }

        if (filled($row['reason'])) {
            $key = ImportLookups::key($row['reason']);
            $fees = $fees->filter(fn($fee) => ImportLookups::key($fee->reason) === $key)->values();
            if ($fees->isEmpty()) {
                throw ImportRowException::notFound('The student owes no fee in this category with this reason.', 'reason', $row['reason']);
            }
        }

        if ($fees->count() > 1) {
            throw ImportRowException::invalid(
                'The student owes several fees in this category. Add a Reason column to say which one is paid.',
                'category',
                $row['category']
            );
        }

        return $fees->first();
    }
}
