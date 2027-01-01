<?php

namespace App\Http\Middleware;

use App\Models\Schoolbranches;
use App\Models\Student;
use App\Models\Student\StudentEnrollment;
use App\Models\Teacher;
use App\Support\Student\StudentSubscription;
use App\Support\Teacher\TeacherBranchContext;
use App\Support\Teacher\TeacherSubscription;
use Closure;
use Illuminate\Http\Request;
use App\Services\ApiResponseService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class IdentifyTenant
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $authUser = Auth::user();

        if (!$authUser) {
            return ApiResponseService::error("Unauthenticated", null, 401);
        }

        if ($authUser instanceof Teacher && ($refused = $this->enterTeacherBranch($request, $authUser))) {
            return $refused;
        }
        if ($authUser instanceof Student && ($refused = $this->enterStudentEnrollment($request, $authUser))) {
            return $refused;
        }

        $schoolBranch = Schoolbranches::with(['school'])->find($authUser->school_branch_id);
        if (!$schoolBranch && ($authUser instanceof Teacher || $authUser instanceof Student)) {
            // Only signing out gets here: the teacher no longer works in any branch, or the student is no longer enrolled.
            return $next($request);
        }
        if (!$schoolBranch) {
            return ApiResponseService::error("School Branch Not found", null, 404);
        }

        $request->attributes->set('currentSchool', $schoolBranch);

        // Every authenticated route passes through here, so this is where a
        // student or teacher without an active account activation is stopped:
        // their app then signs them out and asks them to contact their school.
        if ($authUser instanceof Student && !$this->openWithoutActivation($request) && !StudentSubscription::isActive($authUser)) {
            return StudentSubscription::inactiveResponse($authUser);
        }
        if ($authUser instanceof Teacher && !$this->openWithoutActivation($request) && !TeacherSubscription::isActive($authUser)) {
            return TeacherSubscription::inactiveResponse($authUser);
        }

        return $next($request);
    }

    /**
     * Teachers can work in several branches, so theirs is not on the account:
     * see TeacherBranchContext. Returns the refusal when they may not enter
     * the branch they asked for.
     */
    private function enterTeacherBranch(Request $request, Teacher $teacher): ?Response
    {
        $requested = trim((string) $request->header(TeacherBranchContext::HEADER)) ?: null;

        // Signing out must work even after leaving the branch the app still has selected.
        $entered = TeacherBranchContext::enter($teacher, $requested)
            || ($requested !== null && $this->openWithoutActivation($request) && TeacherBranchContext::enter($teacher));

        // The teacher guard resolves its own copy of the user; it must act in the same branch.
        Auth::guard('teacher')->setUser($teacher);

        if ($this->openWithoutActivation($request)) {
            return null;
        }
        if (!$entered) {
            return $this->refuse($request, TeacherBranchContext::NOT_A_MEMBER, 'No Access To This School', $requested !== null
                ? 'You do not work in this school branch. Choose another of your schools, or contact the school administration.'
                : 'Your account is not assigned to any school branch. Please contact your school administration.');
        }
        // Being active in one branch gives no access to another where the teacher is deactivated.
        if ($teacher->status === 'inactive') {
            return $this->refuse($request, 'ACCOUNT_DEACTIVATED', 'Account Deactivated', 'Your Teacher account is currently deactivated. Please contact administration.');
        }

        return null;
    }

    /**
     * A student acts in the branch of their current enrolment, and only there:
     * earlier enrolments, in this branch or another, give no access. Returns
     * the refusal when they have no enrolment they may use now.
     */
    private function enterStudentEnrollment(Request $request, Student $student): ?Response
    {
        $enrollment = $student->currentEnrollment()->first();
        if ($enrollment) {
            $student->enterEnrollment($enrollment);
        }

        if ($this->openWithoutActivation($request)) {
            return null;
        }
        if (!$enrollment) {
            return $this->refuse($request, 'NO_CURRENT_ENROLLMENT', 'Not Enrolled', 'You are not currently enrolled in a school branch. Please contact your school administration.');
        }
        if ($enrollment->enrollment_status === StudentEnrollment::SUSPENDED) {
            return $this->refuse($request, 'ENROLLMENT_SUSPENDED', 'Enrolment Suspended', 'Your enrolment is suspended. Please contact your school administration.');
        }

        return null;
    }

    private function refuse(Request $request, string $code, string $title, string $description): Response
    {
        return response()->json([
            'status' => 'error',
            'message' => $code,
            'data' => null,
            'errors' => [
                'title' => $title,
                'description' => $description,
                'path' => $request->path(),
            ],
            'meta' => [
                'error_code' => $code,
                'timestamp' => now()->toDateTimeString(),
            ],
        ], 403);
    }

    /** Signing out (and forgetting this phone for push) works without an activation. */
    private function openWithoutActivation(Request $request): bool
    {
        $name = $request->route()?->getName() ?? '';

        return in_array($name, ['student.logout', 'teacher.logout'], true) || str_ends_with($name, 'device.unregister');
    }
}
