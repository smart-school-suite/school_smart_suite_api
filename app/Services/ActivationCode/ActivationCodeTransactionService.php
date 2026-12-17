<?php

namespace App\Services\ActivationCode;

use App\Exceptions\AppException;
use App\Models\SchoolTransaction;

class ActivationCodeTransactionService
{
    public function getTransactions(object $currentSchool)
    {
        $transactions = SchoolTransaction::where("school_branch_id", $currentSchool->id)
            ->where("type", "activation_code_purchase")
            ->with(['paymentMethod', 'activationCodes' => fn ($q) => $q->with('activationCodeType')->withExists('activationCodeUsage as is_used')])
            ->orderByDesc('created_at')
            ->get();
        if ($transactions->isEmpty()) {
            throw new AppException(
                "No Transactions Found",
                404,
                "No Transactions Found",
                "No Transactions Found In Order to view transaction you must make purchase of activation codes"
            );
        }

        return $transactions->map(fn ($transaction) => $this->present($transaction));
    }

    /** One purchase with every code it bought. */
    public function getTransactionDetails(object $currentSchool, string $transactionId)
    {
        $transaction = SchoolTransaction::where("school_branch_id", $currentSchool->id)
            ->where("type", "activation_code_purchase")
            ->with(['paymentMethod', 'activationCodes' => fn ($q) => $q->with('activationCodeType')->withExists('activationCodeUsage as is_used')->orderBy('code')])
            ->find($transactionId);
        if (!$transaction) {
            throw new AppException(
                "Transaction Not Found",
                404,
                "Transaction Not Found",
                "This activation code purchase could not be found."
            );
        }

        return [
            ...$this->present($transaction),
            'codes' => $transaction->activationCodes->map(fn ($code) => [
                'id' => $code->id,
                'code' => $code->code,
                'code_type' => $code->activationCodeType?->type,
                'price' => $code->price,
                'used_status' => $code->is_used ? 'used' : 'unused',
                'expires_at' => $code->expires_at,
            ])->values(),
        ];
    }

    private function present(SchoolTransaction $transaction): array
    {
        $codes = $transaction->activationCodes;
        $byType = fn (string $type) => $codes->filter(fn ($code) => $code->activationCodeType?->type === $type);

        return [
            "id" => $transaction->id,
            "type" => "Activation Code",
            "amount" => $transaction->amount,
            "payment_ref" => $transaction->payment_ref,
            "transaction_id" => $transaction->transaction_id,
            "payment_method" => $transaction->paymentMethod->name ?? null,
            "status" => $transaction->status,
            "codes_count" => $codes->count(),
            "used_codes" => $codes->where('is_used', true)->count(),
            "teacher_codes" => $byType('teacher')->count(),
            "student_codes" => $byType('student')->count(),
            "teacher_amount" => (float) $byType('teacher')->sum('price'),
            "student_amount" => (float) $byType('student')->sum('price'),
            "created_at" => $transaction->created_at,
            "updated_at" => $transaction->updated_at
        ];
    }
}
