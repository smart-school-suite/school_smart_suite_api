<?php

namespace App\Http\Middleware;

use App\Models\Edumanageadmin;
use App\Services\ApiResponseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only app admins through. "auth:sanctum" alone accepts a token of any
 * kind of user, so routes for app admins need this after it.
 */
class EnsureAppAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() instanceof Edumanageadmin) {
            return ApiResponseService::error('Only app admins may do this.', null, 403);
        }

        return $next($request);
    }
}
