<?php

namespace App\Console\Commands\AppAdmin;

use App\Exceptions\AuthException;
use App\Http\Requests\AppAdmin\CreateAppAdminRequest;
use App\Services\Auth\AppAdmin\CreateAppAdminService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/** Creates the first app admin: the register endpoint needs one signed in. */
class CreateAppAdminCommand extends Command
{
    protected $signature = 'app-admin:create {name} {email} {phone_number}';

    protected $description = 'Create a platform super administrator and email them their password';

    public function handle(CreateAppAdminService $createAppAdminService): int
    {
        $validator = Validator::make(
            $this->arguments(),
            (new CreateAppAdminRequest())->rules()
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }

        try {
            $appAdmin = $createAppAdminService->createAppAdmin($validator->validated(), 'appSuperAdmin');
        } catch (AuthException $e) {
            $this->error($e->getPrevious()?->getMessage() ?? $e->getMessage());
            return self::FAILURE;
        }

        $this->info("App admin created. The password is being emailed to {$appAdmin->email}.");

        return self::SUCCESS;
    }
}
