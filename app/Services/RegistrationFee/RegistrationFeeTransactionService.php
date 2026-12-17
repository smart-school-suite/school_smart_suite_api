<?php

namespace App\Services\RegistrationFee;

use App\Exceptions\AppException;
use App\Models\RegistrationFeeTransactions;
use App\Services\Notification\StudentNotifier;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Registration fee transactions. Reversing and deleting both remove the
 * payment and recompute the fee's status from what is left; reversing also
 * tells the student. Bulk operations change nothing unless every selected
 * transaction is found.
 */
class RegistrationFeeTransactionService
{
    public function getRegistrationFeeTransactions(object $currentSchool)
    {
        try {
            return RegistrationFeeTransactions::where('school_branch_id', $currentSchool->id)
                ->with([
                    'registrationFee' => fn ($query) => $query->withSum('registrationFeeTransactions as amount_paid_sum', 'amount'),
                    'registrationFee.student.currentAvatar',
                    'registrationFee.specialty.level',
                    'registrationFee.schoolAcademicYear.systemAcademicYear',
                ])
                ->latest()
                ->get();
        } catch (Throwable $e) {
            throw AppException::unexpected('load the registration fee transactions', $e);
        }
    }

    public function getRegistrationFeeTransactionDetails($currentSchool, $transactionId)
    {
        return RegistrationFeeTransactions::where('school_branch_id', $currentSchool->id)
            ->with(['registrationFee.student', 'registrationFee.specialty.level', 'registrationFee.schoolAcademicYear.systemAcademicYear'])
            ->find($transactionId);
    }

    /** Delete a payment record. The fee's status is recomputed without it. */
    public function deleteRegistrationFeeTransaction($currentSchool, $transactionId, $authAdmin)
    {
        return DB::transaction(function () use ($currentSchool, $transactionId) {
            $transaction = $this->findTransaction($transactionId, $currentSchool);
            $transaction->delete();
            $transaction->registrationFee?->syncPaymentStatus();
            return true;
        });
    }

    /** Undo a payment: the transaction is removed and the student told. */
    public function reverseRegistrationFeePaymentTransaction(string $transactionId, object $currentSchool, object $authAdmin)
    {
        $transaction = DB::transaction(function () use ($transactionId, $currentSchool) {
            $transaction = $this->findTransaction($transactionId, $currentSchool);
            $transaction->delete();
            $transaction->registrationFee?->syncPaymentStatus();
            return $transaction;
        });

        app(StudentNotifier::class)->registrationFeePaymentReversed($transaction);

        return $transaction;
    }

    public function bulkDeleteRegistrationFeeTransactions(array $transactionIds, object $currentSchool, object $authAdmin)
    {
        return DB::transaction(function () use ($transactionIds, $currentSchool) {
            $transactions = $this->findTransactions($transactionIds, $currentSchool);
            foreach ($transactions as $transaction) {
                $transaction->delete();
            }
            $transactions->pluck('registrationFee')->filter()->unique('id')->each->syncPaymentStatus();
            return $transactions->values()->all();
        });
    }

    public function bulkReverseRegistrationFeeTransaction($transactionIds, $currentSchool, $authAdmin)
    {
        $transactions = DB::transaction(function () use ($transactionIds, $currentSchool) {
            $transactions = $this->findTransactions($transactionIds, $currentSchool);
            foreach ($transactions as $transaction) {
                $transaction->delete();
            }
            $transactions->pluck('registrationFee')->filter()->unique('id')->each->syncPaymentStatus();
            return $transactions;
        });

        foreach ($transactions as $transaction) {
            app(StudentNotifier::class)->registrationFeePaymentReversed($transaction);
        }

        return $transactions->values()->all();
    }

    private function findTransaction(string $transactionId, object $currentSchool): RegistrationFeeTransactions
    {
        $transaction = RegistrationFeeTransactions::where('school_branch_id', $currentSchool->id)
            ->with('registrationFee')
            ->find($transactionId);

        if (!$transaction) {
            throw new AppException(
                "Registration fee transaction '{$transactionId}' not found for school branch '{$currentSchool->id}'.",
                404,
                'Transaction Not Found',
                'The payment could not be found. It may already have been reversed or deleted.',
                null
            );
        }

        return $transaction;
    }

    private function findTransactions(array $transactionIds, object $currentSchool)
    {
        $ids = collect($transactionIds)->pluck('transaction_id')->filter()->unique()->values();
        $transactions = RegistrationFeeTransactions::where('school_branch_id', $currentSchool->id)
            ->with('registrationFee')
            ->whereIn('id', $ids)
            ->get();

        if ($transactions->count() !== $ids->count()) {
            throw new AppException(
                'Some registration fee transactions were not found for this school branch.',
                404,
                'Transactions Not Found',
                'Some of the selected payments could not be found. Refresh the list and try again; nothing was changed.',
                null
            );
        }

        return $transactions;
    }
}
