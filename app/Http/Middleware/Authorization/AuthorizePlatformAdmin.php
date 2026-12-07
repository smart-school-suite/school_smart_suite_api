<?php

namespace App\Http\Middleware\Authorization;

use App\Exceptions\AppException;
use App\Models\Edumanageadmin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only a platform (SSS) administrator passes. For changes to data every
 * school shares, such as countries, plans and payment methods.
 */
class AuthorizePlatformAdmin
{
    public const ALIAS = 'platform.admin';

    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user() instanceof Edumanageadmin) {
            throw new AppException(
                'Only SSS platform administrators can do this.',
                403,
                'Not Allowed',
                'This changes data shared by every school, so only SSS platform administrators can do it.'
            );
        }

        return $next($request);
    }
}
