<?php

namespace App\Services\Auth\AppAdmin;

use App\Exceptions\AuthException;
use App\Jobs\AuthenticationJobs\SendPasswordVaiMailJob;
use App\Models\Edumanageadmin;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CreateAppAdminService
{
    /** Creates the admin and emails them a generated password. */
    public function createAppAdmin(array $adminData, string $role = 'appAdmin'): Edumanageadmin
    {
        try {
            if (Edumanageadmin::where('email', $adminData['email'])->exists()) {
                throw new AuthException(
                    "This email address is already in use.",
                    409,
                    "Email Already Exists",
                    "The email '{$adminData['email']}' is already associated with an app admin account. Please use a different email."
                );
            }

            $password = bin2hex(random_bytes(6));

            $appAdmin = DB::transaction(function () use ($adminData, $password, $role) {
                $appAdmin = Edumanageadmin::create([
                    'name'         => $adminData['name'],
                    'email'        => $adminData['email'],
                    'phone_number' => $adminData['phone_number'],
                    'password'     => Hash::make($password),
                ]);
                $appAdmin->assignRole($role);

                return $appAdmin;
            });

            SendPasswordVaiMailJob::dispatch($password, $appAdmin->email);

            return $appAdmin->unsetRelation('roles');
        } catch (AuthException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AuthException(
                "An unexpected error occurred. Please try again later.",
                500,
                "Server Error",
                "We were unable to create the app admin account due to an unexpected issue.",
                $e
            );
        }
    }
}
