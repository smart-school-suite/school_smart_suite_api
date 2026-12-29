<?php

/*
|--------------------------------------------------------------------------
| Push notifications (Firebase Cloud Messaging)
|--------------------------------------------------------------------------
|
| Push is one delivery channel next to the database (in-app list) and Ably
| (real time). The database row is the source of truth; a push carries its
| id as data.notification_id so the apps can drop the duplicate Ably event.
|
| Values come from Infisical through .env. Code reads them only through
| config('push.*'): config is cached in production, so env() would return
| null outside this file.
|
| See docs/notifications.md.
*/

return [

    // FCM_ENABLED=false stops all pushes. The database and Ably channels
    // keep working.
    'enabled' => filter_var(env('FCM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // Firebase project the service account must belong to.
    'project_id' => env('FCM_PROJECT_ID'),

    // The Firebase Admin service account. In production this is the whole
    // JSON document, stored in Infisical as one secret. Base64-encoded JSON
    // and, for local development only, a path to a JSON file also work.
    // Never log or return this value.
    'credentials' => env('FIREBASE_CREDENTIALS'),

    // Queue the push jobs run on. The worker in
    // docker/laravel-queue-worker.conf listens on "push,default", so pushes
    // go out before bulk work.
    'queue' => env('PUSH_QUEUE', 'push'),

    // Retries for temporary FCM failures (timeouts, 5xx, quota).
    'tries' => (int) env('PUSH_TRIES', 5),
    'backoff' => [10, 30, 90, 300],

    // Android notification channel created by the apps.
    'android_channel_id' => env('FCM_ANDROID_CHANNEL_ID', 'sss-general'),

    // Messages older than this are not worth sending any more.
    'ttl_seconds' => (int) env('FCM_TTL_SECONDS', 86400),

    // notifications:push-sweep re-dispatches database notifications that
    // never got a push (a lost queue insert), created between these bounds.
    'sweep' => [
        'older_than_minutes' => 5,
        'newer_than_minutes' => 120,
        'limit' => 500,
    ],

    // A device that keeps failing for reasons other than an invalid token
    // is dropped after this many consecutive failures.
    'max_device_failures' => 10,

    /*
    |----------------------------------------------------------------------
    | Categories
    |----------------------------------------------------------------------
    |
    | Every notification gets a category from its data "type" (types below)
    | or, when it has none, from its class name (patterns below, first
    | match wins). Users can turn push off per category; only categories in
    | "push_categories" are pushed at all. "activity" covers admin records
    | of what happened (a student was created, a department deleted…): they
    | stay in the in-app list and on Ably but do not buzz a phone.
    */
    'push_categories' => [
        'exams', 'timetable', 'fees', 'announcements', 'events',
        'academic', 'elections', 'teaching', 'account',
    ],

    'types' => [
        'exam_results_available' => 'exams',
        'exam_resit_results_available' => 'exams',
        'exam_timetable_published' => 'exams',
        'exam_timetable_updated' => 'exams',
        'resit_timetable_published' => 'exams',
        'resit_timetable_updated' => 'exams',
        'exam' => 'exams',
        'timetable_available' => 'timetable',
        'timetable_updated' => 'timetable',
        'fee_schedule_available' => 'fees',
        'fee_schedule_updated' => 'fees',
        'tuition_fee_payment_received' => 'fees',
        'additional_fee_payment_received' => 'fees',
        'registration_fee_payment_received' => 'fees',
        'resit_fee_payment_received' => 'fees',
        'tuition_fee_payment_reversed' => 'fees',
        'additional_fee_payment_reversed' => 'fees',
        'registration_fee_payment_reversed' => 'fees',
        'resit_fee_payment_reversed' => 'fees',
        'additional_fee_charged' => 'fees',
        'additional_fee_updated' => 'fees',
        'additional_fee_reminder' => 'fees',
        'resit_payment_successful' => 'fees',
        'fee' => 'fees',
        'announcement' => 'announcements',
        'scheduled_announcement' => 'announcements',
        'scheduled_announcement_reminder' => 'announcements',
        'school_events' => 'events',
        'new_semester_available' => 'academic',
        'specialty_assigned' => 'academic',
        'specialty_removed' => 'academic',
        'semester_updated' => 'academic',
        'school_event_cancelled' => 'events',
        'student_promoted' => 'academic',
        'student_repeating' => 'academic',
        'student_graduated' => 'academic',
        'election_application_open' => 'elections',
        'election_voting_open' => 'elections',
        'election_results_published' => 'elections',
        'election_winner' => 'elections',
        'candidacy_approved' => 'elections',
        'candidacy_rejected' => 'elections',
        'availability_request' => 'teaching',
        'availability_submitted' => 'teaching',
        'course_assigned' => 'teaching',
        'course_removed' => 'teaching',
        'course_activated' => 'teaching',
        'course_deactivated' => 'teaching',
        'branch_joined' => 'account',
        'branch_left' => 'account',
        'branch_transferred' => 'account',
        'account_activated' => 'account',
        'account_deactivated' => 'account',
        'test' => 'account',
        'subscription_activated' => 'account',
        'subscription_renewal_reminder' => 'account',
        'admin_fee_schedule_published' => 'activity',
        'exam_created' => 'activity',
        'exam_timetable_created' => 'activity',
        'student_created' => 'activity',
        'student' => 'activity',
        'department' => 'activity',
    ],

    'class_patterns' => [
        '/^Admin/' => 'activity',
        '/Election|Candidacy|Vote/' => 'elections',
        '/Result/' => 'exams',
        '/ExamTimetable/' => 'exams',
        '/Timetable/' => 'timetable',
        '/Fee|Payment|Tuition/' => 'fees',
        '/Announcement/' => 'announcements',
        '/Event/' => 'events',
        '/Semester|Specialty|Promotion|Graduation/' => 'academic',
        '/Availability|Course/' => 'teaching',
        '/Subscription|ActivationCode/' => 'account',
    ],
];
