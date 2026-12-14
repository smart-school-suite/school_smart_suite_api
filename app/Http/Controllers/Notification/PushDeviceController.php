<?php

namespace App\Http\Controllers\Notification;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notification\RegisterPushDeviceRequest;
use App\Http\Requests\Notification\UnregisterPushDeviceRequest;
use App\Services\ApiResponseService;
use App\Services\Push\PushDeviceService;

/** Push token registration for the signed-in student, teacher or admin. */
class PushDeviceController extends Controller
{
    public function __construct(private readonly PushDeviceService $devices) {}

    public function index()
    {
        return ApiResponseService::success('Devices Fetched Successfully', $this->devices->list($this->user()), null, 200);
    }

    public function register(RegisterPushDeviceRequest $request)
    {
        $user = $this->user();
        $branch = $request->attributes->get('currentSchool');
        $device = $this->devices->register($user, $branch?->id ?? $user->school_branch_id, $request->validated());

        return ApiResponseService::success('Device Registered Successfully', [
            'id' => $device->id,
            'platform' => $device->platform,
            'device_id' => $device->device_id,
            'last_used_at' => $device->last_used_at,
        ], null, 200);
    }

    public function unregister(UnregisterPushDeviceRequest $request)
    {
        $removed = $this->devices->unregister($this->user(), $request->input('token'), $request->input('device_id'));
        return ApiResponseService::success('Device Unregistered Successfully', ['removed' => $removed], null, 200);
    }

    private function user()
    {
        foreach (['student', 'teacher', 'schooladmin'] as $guard) {
            if ($user = request()->user($guard)) {
                return $user;
            }
        }
        abort(401, 'Unauthenticated.');
    }
}
