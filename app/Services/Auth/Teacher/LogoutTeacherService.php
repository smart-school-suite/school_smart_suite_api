<?php

namespace App\Services\Auth\Teacher;

class LogoutTeacherService
{
    public function logoutTeacher($request)
    {
        $request->user()->currentAccessToken()->delete();
    }
}
