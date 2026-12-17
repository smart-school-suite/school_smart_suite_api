<?php

namespace App\Http\Requests\AdditionalFeeCategory;

use App\Http\Requests\Import\ImportFileRequest;

class ImportAdditionalFeeCategoryRequest extends ImportFileRequest
{
    protected function requiredFields(): array
    {
        return [
            'title' => 'category title',
        ];
    }
}
