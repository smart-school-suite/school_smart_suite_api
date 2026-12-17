<?php

namespace App\Services\AdditionalFee;

use App\Services\Notification\StudentNotifier;
use App\Jobs\NotificationJobs\SendAdminAdditionalFeeNotificationJob;
use App\Models\AdditionalFees;
use App\Models\AdditionalFeeTransactions;
use App\Notifications\AdditionalFeePaidNotification;
use Illuminate\Support\Str;
use Exception;
use Illuminate\Support\Facades\DB;
use Throwable;
use App\Exceptions\AppException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Events\Actions\AdminActionEvent;
use App\Events\Actions\StudentActionEvent;
use App\Events\Analytics\FinancialAnalyticsEvent;
use App\Constant\Analytics\Financial\FinancialAnalyticsEvent as FinancialEventConstant;

class AdditionalFeePaymentService
{
    public function payAdditionalFees(array $additionalFeesData, $currentSchool, $authAdmin): AdditionalFeeTransactions
    {
        DB::beginTransaction();

        try {
            $feeId = $additionalFeesData['fee_id'];
            $amountPaid = $additionalFeesData['amount'];

            $additionalFee = AdditionalFees::where('school_branch_id', $currentSchool->id)
                ->with(['feeCategory', 'student', 'specialty'])
                ->lockForUpdate()
                ->find($feeId);

            if (!$additionalFee) {
                throw new AppException(
                    "Student additional fee record ID '{$feeId}' not found for school branch ID '{$currentSchool->id}'.",
                    404,
                    "Fee Record Not Found 🔎",
                    "The specific additional fee record you are trying to pay could not be found. Please verify the ID.",
                    null
                );
            }

            if ($additionalFee->status === 'paid') {
                throw new AppException(
                    "Student additional fee record ID '{$feeId}' is already marked as paid.",
                    409,
                    "Fee Already Paid ✅",
                    "This additional fee is already marked as paid and cannot accept further payments.",
                    null
                );
            }

            $balance = $additionalFee->balance();
            if (AdditionalFees::cents($amountPaid) > AdditionalFees::cents($balance)) {
                throw new AppException(
                    "Amount paid ('{$amountPaid}') exceeds the balance owed ('{$balance}') for this additional fee.",
                    400,
                    "Overpayment Not Allowed 💰",
                    "The amount entered is more than what is still owed on this additional fee ({$balance}). Enter an amount up to the remaining balance.",
                    null
                );
            }

            $transactionId = Str::random(10);
            $feeTransactionId = Str::uuid();

            $transaction = AdditionalFeeTransactions::create([
                'id' => $feeTransactionId,
                'transaction_id' => $transactionId,
                'amount' => $amountPaid,
                'payment_method' => $additionalFeesData['payment_method'],
                'fee_id' => $feeId,
                'school_branch_id' => $currentSchool->id,
            ]);

            $additionalFee->syncPaymentStatus();
            app(StudentNotifier::class)->additionalFeePaymentReceived($transaction);

            DB::commit();



            return $transaction;
        } catch (AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (Throwable $e) {
            throw new AppException(
                "A system error occurred during the fee payment process: " . $e->getMessage(),
                500,
                "Payment Processing Failed 🛑",
                "We were unable to finalize the payment transaction due to a critical system error. The payment has been rolled back. Please try again or contact support.",
                null
            );
        }
    }
    public function reverseTransaction($transactionId, $currentSchool, $authAdmin)
    {
        DB::beginTransaction();
        try {
            $transaction = AdditionalFeeTransactions::where('school_branch_id', $currentSchool->id)
                ->with(['additionFee.specialty'])
                ->find($transactionId);

            if (!$transaction) {
                DB::rollBack();
                throw new AppException(
                    "Additional Fee Transaction ID '{$transactionId}' not found for school branch ID '{$currentSchool->id}'.",
                    404,
                    "Transaction Not Found 🔎",
                    "We couldn't locate the specific transaction record you are trying to reverse. Please ensure the Transaction ID is correct.",
                    null
                );
            }

            $additionalFees = AdditionalFees::where('id', $transaction->fee_id)
                ->where('school_branch_id', $currentSchool->id)
                ->first();

            if (!$additionalFees) {
                DB::rollBack();
                throw new AppException(
                    "Associated Additional Fee record (ID: {$transaction->fee_id}) not found for transaction ID '{$transactionId}'.",
                    404,
                    "Associated Fee Missing ⚠️",
                    "The original fee record linked to this transaction is missing from the database. Reversal cannot be completed. Please contact support.",
                    null
                );
            }

            $transaction->delete();
            $additionalFees->syncPaymentStatus();
            app(StudentNotifier::class)->additionalFeePaymentReversed($transaction);
            DB::commit();

            return $transaction;
        } catch (AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (Exception $e) {
            DB::rollBack();
            throw new AppException(
                "A critical error occurred while attempting to reverse transaction ID '{$transactionId}': " . $e->getMessage(),
                500,
                "Reversal Failed Due to System Error 🛑",
                "We were unable to complete the transaction reversal due to an unexpected system issue. The operation has been rolled back. Please try again or contact support.",
                null
            );
        }
    }
    public function getAdditionalFeesTransactions($currentSchool)
    {
        try {
            $getAdditionalFeesTransactions = AdditionalFeeTransactions::where("school_branch_id", $currentSchool->id)
                ->with([
                    'additionFee' => fn ($query) => $query->withSum('additionalFeeTranctions as amount_paid_sum', 'amount'),
                    'additionFee.feeCategory',
                    'additionFee.student.specialty.level',
                    'additionFee.student.currentAvatar',
                ])
                ->latest()
                ->get();

            if ($getAdditionalFeesTransactions->isEmpty()) {
                throw new AppException(
                    "No additional fees transactions were found for this school branch.",
                    404,
                    "No Transactions Found",
                    "There are no records of additional fee transactions available in the system for your school branch.",
                    null
                );
            }

            return $getAdditionalFeesTransactions;
        } catch (AppException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AppException(
                "An unexpected error occurred while retrieving additional fee transactions.",
                500,
                "Internal Server Error",
                "A server-side issue prevented the list of transactions from being retrieved successfully.",
                null
            );
        }
    }
    public function deleteTransaction($transactionId, $currentSchool, $authAdmin)
    {
        DB::beginTransaction();
        try {
            $transaction = AdditionalFeeTransactions::where('school_branch_id', $currentSchool->id)
                ->with(['additionFee.specialty'])
                ->findOrFail($transactionId);

            $transaction->delete();

            DB::commit();

            return $transaction;
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            throw new AppException(
                "Additional Fee Transaction ID '{$transactionId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Transaction Not Found 🔎",
                "We couldn't locate the specific transaction record you are trying to delete. Please ensure the Transaction ID is correct.",
                null
            );
        } catch (Exception $e) {
            DB::rollBack();
            throw new AppException(
                "A critical error occurred while attempting to delete transaction ID '{$transactionId}': " . $e->getMessage(),
                500,
                "Deletion Failed Due to System Error 🛑",
                "We were unable to complete the transaction deletion due to an unexpected system issue. The operation has been rolled back. Please try again or contact support.",
                null
            );
        }
    }
    public function getTransactionDetail($transationId, $currentSchool)
    {
        try {
            $transactionDetials = AdditionalFeeTransactions::where("school_branch_id", $currentSchool->id)
                ->with(['additionFee', 'additionFee.feeCategory', 'additionFee.student', 'additionFee.specialty', 'additionFee.level'])
                ->findOrFail($transationId);

            return $transactionDetials;
        } catch (ModelNotFoundException $e) {
            throw new AppException(
                "Additional Fee Transaction ID '{$transationId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Transaction Details Not Found 🔎",
                "We couldn't find the details for the specific transaction you requested. Please verify the Transaction ID and ensure it belongs to your school branch.", // Detailed User Message
                null
            );
        } catch (Exception $e) {
            throw new AppException(
                "An unexpected error occurred while fetching transaction details: " . $e->getMessage(),
                500,
                "Data Retrieval Failed 🛑",
                "We were unable to load the transaction details due to a system error. Please try again or contact support.",
                null
            );
        }
    }
    public function bulkDeleteTransaction($transactionIds, $currentSchool, $authAdmin)
    {
        if (empty($transactionIds)) {
            throw new AppException(
                "No transaction IDs were provided for bulk deletion.",
                400,
                "No IDs Provided 📝",
                "Please provide a list of transaction IDs you wish to delete.",
                null
            );
        }

        $successfulDeletions = [];
        $failedIds = [];
        $studentIds = [];
        $allTransactionIds = collect($transactionIds)->pluck('transaction_id')->toArray();

        try {
            DB::beginTransaction();

            foreach ($transactionIds as $item) {
                $transactionId = $item['transaction_id'];

                try {
                    $transaction = AdditionalFeeTransactions::where("school_branch_id", $currentSchool->id)
                        ->with(['additionFee'])
                        ->findOrFail($transactionId);
                    $transaction->delete();

                    $successfulDeletions[] = $transactionId;
                    $studentIds[] = $transaction->additionFee->student_id;
                } catch (ModelNotFoundException $e) {
                    $failedIds[] = $transactionId;
                }
            }

            if (count($failedIds) > 0) {
                DB::rollBack();
                $notFoundList = implode(', ', $failedIds);

                throw new AppException(
                    "Bulk delete failed because the following transaction IDs were not found: {$notFoundList}",
                    404,
                    "Partial Deletion Failed ⚠️",
                    "We could not find some of the transaction records you attempted to delete. The entire operation has been cancelled. Please check the following IDs: {$notFoundList}",
                    null
                );
            }
            DB::commit();
            return $successfulDeletions;
        } catch (AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (Exception $e) {
            DB::rollBack();
            throw new AppException(
                "A critical error occurred during the bulk transaction deletion process: " . $e->getMessage(),
                500,
                "Bulk Deletion Failed Due to System Error 🛑",
                "We were unable to complete the deletion due to an unexpected system issue. The operation has been rolled back. Please try again or contact support.",
                null
            );
        }
    }
    public function bulkReverseTransaction($transactionIds, $currentSchool, $authAdmin)
    {

        if (empty($transactionIds)) {
            throw new AppException(
                "No transaction IDs were provided for bulk reversal.",
                400,
                "No IDs Provided 📝",
                "Please provide a list of transaction IDs you wish to reverse.",
                null
            );
        }

        $reversedTransactions = [];
        $allTransactionIds = collect($transactionIds)->pluck('transaction_id')->toArray();
        $notFoundIds = [];
        $missingFeeIds = [];
        $studentIds = [];

        DB::beginTransaction();

        try {
            foreach ($transactionIds as $item) {
                $transactionId = $item['transaction_id'];

                $transaction = AdditionalFeeTransactions::where('school_branch_id', $currentSchool->id)
                    ->find($transactionId);

                if (!$transaction) {
                    $notFoundIds[] = $transactionId;
                    continue;
                }

                $additionalFees = AdditionalFees::where('id', $transaction->fee_id)
                    ->with(['specialty'])
                    ->where('school_branch_id', $currentSchool->id)
                    ->first();


                if (!$additionalFees) {
                    $missingFeeIds[] = $transactionId;
                    continue;
                }

                $transaction->delete();
                $additionalFees->syncPaymentStatus();
                app(StudentNotifier::class)->additionalFeePaymentReversed($transaction);

                $reversedTransactions[] = [
                    'transaction_id' => $transactionId,
                    'additional_fee_id' => $additionalFees->id,
                ];
                $studentIds[] =  $additionalFees->student_id;
            }


            if (!empty($notFoundIds) || !empty($missingFeeIds)) {
                DB::rollBack();

                $messages = [];
                if (!empty($notFoundIds)) {
                    $messages[] = "The following transaction IDs were not found: " . implode(', ', $notFoundIds) . ".";
                }
                if (!empty($missingFeeIds)) {
                    $messages[] = "The following transactions had their associated fee records missing (System Error): " . implode(', ', $missingFeeIds) . ".";
                }

                throw new AppException(
                    "Bulk reversal failed due to missing records. Details: " . implode(' | ', $messages),
                    404,
                    "Bulk Reversal Failed Due to Missing Records ⚠️",
                    "The entire operation was rolled back because some records required for the reversal were missing or invalid. Details: " . implode(' ', $messages),
                    null
                );
            }

            DB::commit();
            return $reversedTransactions;
        } catch (AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (Exception $e) {
            DB::rollBack();
            throw new AppException(
                "A critical error occurred during the bulk transaction reversal process: " . $e->getMessage(),
                500,
                "Bulk Reversal Failed Due to System Error 🛑",
                "We were unable to complete the reversal due to an unexpected system issue. The operation has been rolled back. Please try again or contact support.",
                null
            );
        }
    }
    public function bulkPayAdditionalFee($feeDataList, $currentSchool, $authAdmin)
    {
        if (empty($feeDataList)) {
            throw new AppException(
                "The bulk payment list is empty.",
                400,
                "No Fees Provided 📝",
                "Please provide a list of additional fees to process for bulk payment.",
                null
            );
        }

        $transactionsToInsert = [];
        $failedPayments = [];
        $feeIds = collect($feeDataList)->pluck('fee_id')->toArray();

        DB::beginTransaction();

        try {
            $additionalFees = AdditionalFees::where('school_branch_id', $currentSchool->id)
                ->whereIn('id', $feeIds)
                ->with(['feeCategory', 'student', 'specialty'])
                ->withSum('additionalFeeTranctions as amount_paid_sum', 'amount')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            // What each fee still owes, reduced as this batch pays it, so two
            // rows for one fee cannot together pay more than its balance.
            $remaining = $additionalFees->map(fn ($fee) => $fee->balance());

            foreach ($feeDataList as $feeData) {
                $feeId = $feeData['fee_id'];
                $amountPaid = $feeData['amount'];
                $additionalFee = $additionalFees->get($feeId);

                if (!$additionalFee) {
                    $failedPayments[] = ['id' => $feeId, 'reason' => "Fee record not found for this school branch."];
                    continue;
                }

                if ($additionalFee->status === 'paid') {
                    $failedPayments[] = ['id' => $feeId, 'reason' => "Fee is already marked as paid."];
                    continue;
                }

                if (AdditionalFees::cents($amountPaid) > AdditionalFees::cents($remaining[$feeId])) {
                    $failedPayments[] = ['id' => $feeId, 'reason' => "Amount paid ({$amountPaid}) exceeds the balance owed ({$remaining[$feeId]})."];
                    continue;
                }
                $remaining[$feeId] = round($remaining[$feeId] - (float) $amountPaid, 2);

                $transactionsToInsert[] = [
                    'id' => $transactionUuid = Str::uuid()->toString(),
                    'transaction_id' => 'ADF-' . substr(str_replace('-', '', $transactionUuid), 0, 10),
                    'amount' => $amountPaid,
                    'payment_method' => $feeData['payment_method'],
                    'fee_id' => $feeId,
                    'school_branch_id' => $currentSchool->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $notificationData[] = [
                    'student' => $additionalFee->student,
                    'student_name' => $additionalFee->student ? $additionalFee->student->name : 'N/A',
                    'amount_paid' => $amountPaid,
                    'fee_reason' => $additionalFee->reason,
                    'category_title' => $additionalFee->feeCategory->title ?? 'N/A',
                    'payment_method' => $feeData['payment_method'],
                    'fee_id' => $feeId,
                ];

                $studentIds[] = $additionalFee->student_id;
            }

            if (!empty($failedPayments)) {
                $failedList = collect($failedPayments)->map(fn($f) => "ID {$f['id']} ({$f['reason']})")->implode('; ');

                throw new AppException(
                    "Bulk payment failed for one or more fees. Failed IDs: " . implode(', ', collect($failedPayments)->pluck('id')->toArray()),
                    400,
                    "Bulk Payment Failed 🛑",
                    "The entire batch payment was stopped because of errors in the payment data for some fees. Details: {$failedList}",
                    null
                );
            }

            if (empty($transactionsToInsert)) {
                throw new AppException(
                    "No valid fees remain to be paid after all checks.",
                    400,
                    "No Valid Fees 📝",
                    "All fees provided were either already paid or had incorrect data.",
                    null
                );
            }

            DB::table('additional_fee_transactions')->insert($transactionsToInsert);

            collect($transactionsToInsert)->pluck('fee_id')->unique()
                ->each(fn ($feeId) => $additionalFees->get($feeId)->syncPaymentStatus());

            DB::commit();

            $newTransactionIds = collect($transactionsToInsert)->pluck('id')->toArray();
            $transactions = AdditionalFeeTransactions::whereIn('id', $newTransactionIds)->get();
            $transactions->each(fn ($t) => app(StudentNotifier::class)->additionalFeePaymentReceived($t));
            return $transactions;
        } catch (AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (Throwable $e) {
            DB::rollBack();
            throw new AppException(
                "A critical system error occurred during the bulk fee payment process: " . $e->getMessage(),
                500,
                "Payment Processing Failed 🚨",
                "We were unable to finalize the payment due to a critical system error. The operation has been rolled back. Please try again or contact support.",
                null
            );
        }
    }
}
