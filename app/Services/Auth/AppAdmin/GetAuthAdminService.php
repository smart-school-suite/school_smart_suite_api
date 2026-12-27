<?php

namespace App\Services\Auth\AppAdmin;

class GetAuthAdminService
{
    public function getAuthAppAdmin()
    {
        return ['authAppAdmin' => auth()->guard('appAdmin')->user()];
    }
}
