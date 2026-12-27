<?php

namespace App\Http\Middleware;

use App\Models\Schoolbranches;
use App\Models\Student;
use App\Support\Student\StudentSubscription;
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

        $schoolBranch = Schoolbranches::with(['school'])->find($authUser->school_branch_id);
        if (!$schoolBranch) {
            return ApiResponseService::error("School Branch Not found", null, 404);
        }

        $request->attributes->set('currentSchool', $schoolBranch);

        // Every authenticated route passes through here, so this is where a
        // student without an active account activation is stopped: the app
        // then signs them out and asks them to contact their school.
        if ($authUser instanceof Student && !$this->openWithoutActivation($request) && !StudentSubscription::isActive($authUser)) {
            return StudentSubscription::inactiveResponse($authUser);
        }

        return $next($request);
    }

    /** Signing out (and forgetting this phone for push) works without an activation. */
    private function openWithoutActivation(Request $request): bool
    {
        $name = $request->route()?->getName() ?? '';

        return $name === 'student.logout' || str_ends_with($name, 'device.unregister');
    }
}
