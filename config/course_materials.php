<?php

// Learning materials teachers share with their classes. See docs/course-materials.md.
return [

    // The R2 bucket the files are kept in, with the account and key of the `r2`
    // disk. Not that disk's own bucket: pictures are public there, at the CDN's
    // address, and a signed link shows a file's path. No default on purpose:
    // without it, or with the pictures' bucket, nothing is uploaded.
    'bucket' => env('R2_MATERIALS_BUCKET'),

    // Largest file, in megabytes. Read through App\Services\CourseMaterial\MaterialLimits.
    'max_file_mb' => (int) env('COURSE_MATERIAL_MAX_MB', 50),

    // How long an upload link can be used to start sending a file.
    'upload_url_minutes' => 15,

    // How long an upload can be retried and finished before a new one is needed.
    'upload_session_minutes' => 120,

    // How long a download link can be used to start a download.
    'download_url_minutes' => 5,

    // Uploads one teacher can have going at the same time.
    'max_open_uploads' => 10,

    // Finished, failed and expired upload sessions are kept this long for support.
    'keep_sessions_days' => 30,
];
