<?php

namespace App\Http\Requests\AdditionalFee;

use App\Http\Requests\Import\ImportFileRequest;

class ImportAdditionalFeePaymentRequest extends ImportFileRequest
{
    protected function requiredFields(): array
    {
        return [
            'student' => 'student',
            'category' => 'category',
            'amount' => 'amount paid',
        ];
    }
}
