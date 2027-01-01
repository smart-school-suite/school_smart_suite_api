<?php

//use Illuminate\Support\Facades\Broadcast;

//Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
// return (int) $user->id === (int) $id;
//});

use App\Models\Teacher;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('election.results.{schoolBranchId}.{electionId}', function ($user, $schoolBranchId, $electionId) {
    if ($user instanceof Teacher) {
        return $user->memberships()->current()->where('school_branch_id', $schoolBranchId)->where('status', 'active')->exists();
    }

    return (string) $user->school_branch_id === (string) $schoolBranchId;
}, ['guards' => ['student', 'teacher', 'schooladmin']]);

Broadcast::channel('App.Models.Teacher.{id}', function ($user, $id) {
    return $user->id == $id;
}, ['guards' => ['teacher']]);

Broadcast::channel('App.Models.Student.{id}', function ($user, $id) {
    return $user->id == $id;
}, ['guards' => ['student']]);

Broadcast::channel('App.Models.Schooladmin.{id}', function ($user, $id) {
    return $user->id == $id;
}, ['guards' => ['schooladmin']]);

BroadCast::channel('schoolBranch.{schoolBranchId}.schoolAdmin.{schoolAdminId}.actions', function ($user, $schoolBranchId) {
    return (string) $user->school_branch_id === (string) $schoolBranchId;
}, ['guards' => ['schooladmin']]);

BroadCast::channel('schoolBranch.{schoolBranchId}.student.{studentId}.actions', function ($user, $schoolBranchId) {
    return (string) $user->school_branch_id === (string) $schoolBranchId;
}, ['guards' => ['student']]);

Broadcast::channel('schoolBranch.{schoolBranchId}.schoolAdmin.{schoolAdminId}.semesterTimetable', function ($user, $schoolBranchId) {
    return (string) $user->school_branch_id === (string) $schoolBranchId;
}, ['guards' => ['schooladmin']]);

// Background job progress (imports...), sent to the admin who started the job.
Broadcast::channel('schoolBranch.{schoolBranchId}.schoolAdmin.{schoolAdminId}.jobs', function ($user, $schoolBranchId, $schoolAdminId) {
    return (string) $user->school_branch_id === (string) $schoolBranchId
        && (string) $user->id === (string) $schoolAdminId;
}, ['guards' => ['schooladmin']]);

// Exam timetable generation progress, sent to the admin who started it.
Broadcast::channel('schoolBranch.{schoolBranchId}.schoolAdmin.{schoolAdminId}.examTimetable', function ($user, $schoolBranchId, $schoolAdminId) {
    return (string) $user->school_branch_id === (string) $schoolBranchId
        && (string) $user->id === (string) $schoolAdminId;
}, ['guards' => ['schooladmin']]);

// Resit timetable generation progress, sent to the admin who started it.
Broadcast::channel('schoolBranch.{schoolBranchId}.schoolAdmin.{schoolAdminId}.resitTimetable', function ($user, $schoolBranchId, $schoolAdminId) {
    return (string) $user->school_branch_id === (string) $schoolBranchId
        && (string) $user->id === (string) $schoolAdminId;
}, ['guards' => ['schooladmin']]);

// Aggregated live analytics. The same rule as the reports: AnalyticsAuthorizer.
Broadcast::channel('analytics.platform', function ($user) {
    return app(\App\AnalyticsEngine\Query\AnalyticsAuthorizer::class)->allows($user, \App\AnalyticsEngine\Query\AnalyticsScope::platform());
}, ['guards' => ['appAdmin']]);

Broadcast::channel('analytics.tenant.{schoolId}', function ($user, $schoolId) {
    return app(\App\AnalyticsEngine\Query\AnalyticsAuthorizer::class)->allows($user, \App\AnalyticsEngine\Query\AnalyticsScope::tenant($schoolId));
}, ['guards' => ['schooladmin', 'appAdmin']]);

Broadcast::channel('analytics.branch.{schoolBranchId}', function ($user, $schoolBranchId) {
    return app(\App\AnalyticsEngine\Query\AnalyticsAuthorizer::class)->allows($user, \App\AnalyticsEngine\Query\AnalyticsScope::branch($schoolBranchId));
}, ['guards' => ['schooladmin', 'appAdmin']]);
