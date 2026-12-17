<?php

namespace App\Services\Resit;

use App\Exceptions\AppException;
use App\Jobs\StatisticalJobs\FinancialJobs\ResitFeeStatJob;
use App\Models\ResitFeeTransactions;
use App\Models\Studentresit;
use App\Services\Notification\StudentNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Resit fee payments. A resit can be paid in parts: what was paid is the sum
 * of its transactions, and the status follows it (unpaid, partially_paid,
 * paid). A payment above the balance is refused; reversing or deleting a
 * transaction recomputes the status.
 *
 * Every write runs in one transaction that is rolled back exactly once on
 * failure, and refusals are AppExceptions the app shows as they are.
 */
class ResitPaymentService
{
    public function payResit(array $payload, object $currentSchool, object $authAdmin)
    {
        $transaction = DB::transaction(function () use ($payload, $currentSchool) {
            $resit = $this->findResit($payload['student_resit_id'], $currentSchool, lock: true);
            return $this->recordPayment($resit, $payload['amount'], $payload['payment_method'], $currentSchool);
        });

        $this->afterPayment($transaction, $currentSchool);

        return Studentresit::find($transaction->resitfee_id);
    }

    public function bulkPayStudentResit(array $payments, object $currentSchool, object $authAdmin)
    {
        // Rows for the same resit add up, so check each resit once, on its total.
        $byResit = collect($payments)->groupBy('resit_id');

        $transactions = DB::transaction(function () use ($byResit, $currentSchool) {
            $problems = [];
            $resits = [];

            foreach ($byResit as $resitId => $rows) {
                $resit = Studentresit::where('school_branch_id', $currentSchool->id)
                    ->with(['courses', 'student'])
                    ->lockForUpdate()
                    ->find($resitId);

                if (!$resit) {
                    $problems[] = "A selected resit was not found (it may have been deleted).";
                    continue;
                }

                $total = $rows->sum(fn($row) => (float) $row['amount']);
                $balance = $resit->balance();
                $label = $this->label($resit);

                if ($balance <= 0) {
                    $problems[] = "{$label} is already paid.";
                } elseif (Studentresit::cents($total) > Studentresit::cents($balance)) {
                    $problems[] = "{$label}: {$total} is more than the {$balance} still owed.";
                }

                $resits[$resitId] = $resit;
            }

            if ($problems !== []) {
                throw new AppException(
                    'Bulk resit payment refused: ' . implode(' ', $problems),
                    400,
                    'Some Resits Cannot Take These Payments',
                    'Nothing was paid. ' . implode(' ', $problems),
                    null
                );
            }

            $created = [];
            foreach ($byResit as $resitId => $rows) {
                foreach ($rows as $row) {
                    $created[] = $this->recordPayment($resits[$resitId], $row['amount'], $row['payment_method'], $currentSchool);
                }
            }

            return $created;
        });

        foreach ($transactions as $transaction) {
            $this->afterPayment($transaction, $currentSchool);
        }

        return Studentresit::whereIn('id', $byResit->keys())->get();
    }

    public function getResitPaymentTransactions(object $currentSchool)
    {
        try {
            return ResitFeeTransactions::where('school_branch_id', $currentSchool->id)
                ->with([
                    'studentResit' => fn($query) => $query->withSum('studentResitTransactions as amount_paid_sum', 'amount'),
                    'studentResit.student.specialty.level',
                    'studentResit.student.currentAvatar',
                    'studentResit.courses',
                    'studentResit.exam.examType',
                ])
                ->latest()
                ->get();
        } catch (Throwable $e) {
            throw new AppException(
                'An unexpected error occurred while retrieving resit payment transactions: ' . $e->getMessage(),
                500,
                'Internal Server Error',
                'A server-side issue prevented the list of transactions from being retrieved successfully.',
                null
            );
        }
    }

    public function getTransactionDetails(object $currentSchool, string $transactionId)
    {
        return ResitFeeTransactions::where('school_branch_id', $currentSchool->id)
            ->with(['studentResit', 'studentResit.student', 'studentResit.specialty', 'studentResit.level', 'studentResit.courses'])
            ->find($transactionId);
    }

    /** Delete a payment record. The resit's status is recomputed without it. */
    public function deleteResitFeeTransaction(object $currentSchool, string $transactionId, object $authAdmin)
    {
        return DB::transaction(function () use ($currentSchool, $transactionId) {
            $transaction = $this->findTransaction($transactionId, $currentSchool);
            $transaction->delete();
            $transaction->studentResit?->syncPaymentStatus();
            return $transaction;
        });
    }

    /** Undo a payment: the transaction is removed and the student told. */
    public function reverseResitTransaction(string $transactionId, object $currentSchool, object $authAdmin)
    {
        $transaction = DB::transaction(function () use ($transactionId, $currentSchool) {
            $transaction = $this->findTransaction($transactionId, $currentSchool);
            $transaction->delete();
            $transaction->studentResit?->syncPaymentStatus();
            return $transaction;
        });

        app(StudentNotifier::class)->resitPaymentReversed($transaction);

        return $transaction;
    }

    public function bulkDeleteTransaction(array $transactionIds, object $currentSchool, object $authAdmin)
    {
        return DB::transaction(function () use ($transactionIds, $currentSchool) {
            $transactions = $this->findTransactions($transactionIds, $currentSchool);
            foreach ($transactions as $transaction) {
                $transaction->delete();
            }
            $transactions->pluck('studentResit')->filter()->unique('id')->each->syncPaymentStatus();
            return $transactions->values()->all();
        });
    }

    public function bulkReverseResitTransaction(array $transactionIds, object $currentSchool, object $authAdmin)
    {
        $transactions = DB::transaction(function () use ($transactionIds, $currentSchool) {
            $transactions = $this->findTransactions($transactionIds, $currentSchool);
            foreach ($transactions as $transaction) {
                $transaction->delete();
            }
            $transactions->pluck('studentResit')->filter()->unique('id')->each->syncPaymentStatus();
            return $transactions;
        });

        foreach ($transactions as $transaction) {
            app(StudentNotifier::class)->resitPaymentReversed($transaction);
        }

        return $transactions->values()->all();
    }

    private function findResit(string $resitId, object $currentSchool, bool $lock = false): Studentresit
    {
        $resit = Studentresit::where('school_branch_id', $currentSchool->id)
            ->with(['courses', 'student'])
            ->when($lock, fn($query) => $query->lockForUpdate())
            ->find($resitId);

        if (!$resit) {
            throw new AppException(
                "Student resit '{$resitId}' not found for school branch '{$currentSchool->id}'.",
                404,
                'Resit Not Found',
                'The resit you are paying for could not be found. It may have been deleted.',
                null
            );
        }

        return $resit;
    }

    private function recordPayment(Studentresit $resit, $amount, string $method, object $currentSchool): ResitFeeTransactions
    {
        $balance = $resit->balance();

        if ($balance <= 0) {
            throw new AppException(
                "Resit '{$resit->id}' is already paid.",
                409,
                'Resit Already Paid',
                'This resit fee is already fully paid and cannot take another payment.',
                null
            );
        }

        if (Studentresit::cents($amount) > Studentresit::cents($balance)) {
            throw new AppException(
                "Payment {$amount} exceeds the balance {$balance} of resit '{$resit->id}'.",
                400,
                'Overpayment Not Allowed',
                "The amount is more than what is still owed on this resit ({$balance}). Enter at most the balance.",
                null
            );
        }

        $transaction = ResitFeeTransactions::create([
            'id' => (string) Str::uuid(),
            'transaction_id' => 'TXN-' . strtoupper(Str::random(10)),
            'amount' => $amount,
            'payment_method' => $method,
            'resitfee_id' => $resit->id,
            'school_branch_id' => $currentSchool->id,
        ]);

        $resit->syncPaymentStatus();

        return $transaction;
    }

    private function afterPayment(ResitFeeTransactions $transaction, object $currentSchool): void
    {
        ResitFeeStatJob::dispatch($transaction->id, $currentSchool->id);
        app(StudentNotifier::class)->resitPaymentReceived($transaction);
    }

    private function findTransaction(string $transactionId, object $currentSchool): ResitFeeTransactions
    {
        $transaction = ResitFeeTransactions::where('school_branch_id', $currentSchool->id)
            ->with('studentResit')
            ->find($transactionId);

        if (!$transaction) {
            throw new AppException(
                "Resit transaction '{$transactionId}' not found for school branch '{$currentSchool->id}'.",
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
        $transactions = ResitFeeTransactions::where('school_branch_id', $currentSchool->id)
            ->with('studentResit')
            ->whereIn('id', $ids)
            ->get();

        if ($transactions->count() !== $ids->count()) {
            throw new AppException(
                'Some resit transactions were not found for this school branch.',
                404,
                'Transactions Not Found',
                'Some of the selected payments could not be found. Refresh the list and try again; nothing was changed.',
                null
            );
        }

        return $transactions;
    }

    private function label(Studentresit $resit): string
    {
        $student = $resit->student?->name ?? 'A student';
        $course = $resit->courses?->course_title;
        return $course ? "{$student} ({$course})" : $student;
    }
}
