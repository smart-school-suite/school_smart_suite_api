<?php

namespace App\Services\CourseMaterial;

use Aws\Signature\S3SignatureV4;

/**
 * Signs upload links together with the file's size and type, which the SDK
 * leaves out, so storage itself refuses a file that is not the announced one.
 */
class UploadSignature extends S3SignatureV4
{
    protected function getHeaderBlacklist()
    {
        return array_diff_key(parent::getHeaderBlacklist(), ['content-length' => true, 'content-type' => true]);
    }
}
