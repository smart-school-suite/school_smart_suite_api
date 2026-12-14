<?php

namespace App\Services\Push;

use App\Models\PushDelivery;
use App\Models\UserDevices;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Push tokens per user. A token identifies one app install, so it belongs
 * to whoever signed in on it last: registering it moves it from any other
 * user (a shared phone). A device id keeps one token per install: when FCM
 * refreshes the token, the old one is replaced instead of piling up.
 */
class PushDeviceService
{
    public function register(Model $user, string $branchId, array $data): UserDevices
    {
        return DB::transaction(function () use ($user, $branchId, $data) {
            $owner = ['devicesable_type' => $user->getMorphClass(), 'devicesable_id' => (string) $user->getKey()];
            $token = $data['token'];

            // The same install's older token (refresh), for this user.
            if (! empty($data['device_id'])) {
                UserDevices::where($owner)
                    ->where('device_id', $data['device_id'])
                    ->where('device_token', '!=', $token)
                    ->delete();
            }

            $device = UserDevices::where('device_token', $token)->lockForUpdate()->first() ?? new UserDevices();
            $device->fill($owner + [
                'device_token' => $token,
                'provider' => $data['provider'] ?? 'fcm',
                'platform' => $data['platform'],
                'device_id' => $data['device_id'] ?? null,
                'device_name' => $data['device_name'] ?? null,
                'device_model' => $data['device_model'] ?? null,
                'os_version' => $data['os_version'] ?? null,
                'app_version' => $data['app_version'] ?? null,
                'app_build' => $data['app_build'] ?? null,
                'school_branch_id' => $branchId,
                'last_used_at' => now(),
                'failure_count' => 0,
            ]);
            $device->save();

            return $device;
        });
    }

    /** Only the signed-in user's own devices are removed. */
    public function unregister(Model $user, ?string $token, ?string $deviceId): int
    {
        $query = UserDevices::where('devicesable_type', $user->getMorphClass())
            ->where('devicesable_id', (string) $user->getKey())
            ->where(function ($q) use ($token, $deviceId) {
                if ($token) {
                    $q->orWhere('device_token', $token);
                }
                if ($deviceId) {
                    $q->orWhere('device_id', $deviceId);
                }
            });

        $ids = $query->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }

        // A push already claimed for these devices must not go out after
        // sign-out: close what is still outstanding.
        PushDelivery::whereIn('user_device_id', $ids)
            ->whereNotIn('status', PushDelivery::FINAL)
            ->update(['status' => PushDelivery::SKIPPED, 'error_code' => 'UNREGISTERED_BY_USER', 'updated_at' => now()]);

        return UserDevices::whereIn('id', $ids)->delete();
    }

    public function list(Model $user)
    {
        return UserDevices::where('devicesable_type', $user->getMorphClass())
            ->where('devicesable_id', (string) $user->getKey())
            ->orderByDesc('last_used_at')
            ->get(['id', 'provider', 'platform', 'device_id', 'device_name', 'device_model', 'os_version', 'app_version', 'app_build', 'last_used_at', 'created_at']);
    }
}
