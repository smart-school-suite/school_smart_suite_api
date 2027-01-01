<?php

namespace App\Services\Auth\AppAdmin;

class LogoutAppAdminService
{
    public function logoutAppAdmin($request)
    {
        $request->user()->currentAccessToken()->delete();
    }
}
