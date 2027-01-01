<?php

namespace App\Services\CourseMaterial;

use App\Exceptions\AppException;

/** The file that arrived is not acceptable; sending it again will not help. */
class RejectedFile extends AppException
{
    public function __construct(string $code, string $description)
    {
        parent::__construct($code, 422, 'File Not Accepted', $description);
    }
}
