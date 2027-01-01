<?php

namespace App\Services\CourseMaterial;

/** What storage says about a file it holds. */
class StoredObject
{
    public function __construct(
        public readonly int $size,
        public readonly string $mimeType,
        public readonly string $etag,
    ) {}
}
