<?php

namespace App\Services\RegistrationFee;

use App\Exceptions\AppException;
use App\Jobs\StatisticalJobs\FinancialJobs\RegistrationFeeStatJob;
use App\Models\RegistrationFee;
use App\Models\RegistrationFeeTransactions;
use App\Services\Notification\StudentNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registration fee payments. A fee can be paid in parts: what was paid is
 * the sum of its transactions and the status follows it (not paid,
 * partially_paid, paid). A payment above the balance is refused.
 *
 * Every write runs in one database transaction, and refusals are
 * AppExceptions the app shows as they are (nothing half-written).
 */
class RegistrationFeePayment
{
    public function payRegistrationFees(array $data, object $currentSchool, object $authAdmin)
    {
        $transaction = DB::transaction(function () use ($data, $currentSchool) {
            $fee = $this->findFee($data['registration_fee_id'], $currentSchool);
            return $this->recordPayment($fee, $data['amount'], $data['payment_method'], $currentSchool);
        });

        $this->afterPayment($transaction, $currentSchool);

        return $transaction;
    }

    public function bulkPayRegistrationFee(array $feeDataArray, object $currentSchool, object $authAdmin)
    {
        // Rows for the same fee add up, so each fee is checked once, on its total.
        $byFee = collect($feeDataArray)->groupBy('registration_fee_id');

        $transactions = DB::transaction(function () use ($byFee, $currentSchool) {
            $problems = [];
            $fees = [];

            foreach ($byFee as $feeId => $rows) {
                $fee = RegistrationFee::where('school_branch_id', $currentSchool->id)
                    ->with('student')
                    ->lockForUpdate()
                    ->find($feeId);

                if (!$fee) {
                    $problems[] = 'A selected registration fee was not found (it may have been deleted).';
                    continue;
                }

                $total = $rows->sum(fn ($row) => (float) $row['amount']);
                $balance = $fee->balance();
                $name = $fee->student?->name ?? 'A student';

                if ($balance <= 0) {
                    $problems[] = "{$name}'s registration fee is already paid.";
                } elseif (RegistrationFee::cents($total) > RegistrationFee::cents($balance)) {
                    $problems[] = "{$name}: {$total} is more than the {$balance} still owed.";
                }

                $fees[$feeId] = $fee;
            }

            if ($problems !== []) {
                throw new AppException(
                    'Bulk registration fee payment refused: ' . implode(' ', $problems),
                    400,
                    'Some Fees Cannot Take These Payments',
                    'Nothing was paid. ' . implode(' ', $problems),
                    null
                );
            }

            $created = [];
            foreach ($byFee as $feeId => $rows) {
                foreach ($rows as $row) {
                    $created[] = $this->recordPayment($fees[$feeId], $row['amount'], $row['payment_method'], $currentSchool);
                }
            }

            return $created;
        });

        foreach ($transactions as $transaction) {
            $this->afterPayment($transaction, $currentSchool);
        }

        return RegistrationFee::whereIn('id', $byFee->keys())->get();
    }

    private function findFee(string $feeId, object $currentSchool): RegistrationFee
    {
        $fee = RegistrationFee::where('school_branch_id', $currentSchool->id)
            ->with('student')
            ->lockForUpdate()
            ->find($feeId);

        if (!$fee) {
            throw new AppException(
                "Registration fee '{$feeId}' not found for school branch '{$currentSchool->id}'.",
                404,
                'Registration Fee Not Found',
                'The registration fee you are paying for could not be found. It may have been deleted.',
                null
            );
        }

        return $fee;
    }

    private function recordPayment(RegistrationFee $fee, $amount, string $method, object $currentSchool): RegistrationFeeTransactions
    {
        $balance = $fee->balance();

        if ($balance <= 0) {
            throw new AppException(
                "Registration fee '{$fee->id}' is already paid.",
                409,
                'Registration Fee Already Paid',
                'This registration fee is already fully paid and cannot take another payment.',
                null
            );
        }

        if (RegistrationFee::cents($amount) > RegistrationFee::cents($balance)) {
            throw new AppException(
                "Payment {$amount} exceeds the balance {$balance} of registration fee '{$fee->id}'.",
                400,
                'Overpayment Not Allowed',
                "The amount is more than what is still owed on this registration fee ({$balance}). Enter at most the balance.",
                null
            );
        }

        $transaction = RegistrationFeeTransactions::create([
            'id' => (string) Str::uuid(),
            'transaction_id' => 'TXN-' . strtoupper(Str::random(10)),
            'amount' => $amount,
            'payment_method' => $method,
            'registrationfee_id' => $fee->id,
            'school_branch_id' => $currentSchool->id,
        ]);

        $fee->syncPaymentStatus();

        return $transaction;
    }

    private function afterPayment(RegistrationFeeTransactions $transaction, object $currentSchool): void
    {
        RegistrationFeeStatJob::dispatch($transaction->id, $currentSchool->id);
        app(StudentNotifier::class)->registrationFeePaymentReceived($transaction);
    }
}
