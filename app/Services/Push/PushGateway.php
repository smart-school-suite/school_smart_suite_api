<?php

namespace App\Services\Push;

/**
 * Sends one push to one device token. The FCM implementation is bound in
 * AppServiceProvider; tests bind a fake.
 */
interface PushGateway
{
    public function send(string $token, string $platform, PushMessage $message): PushResult;
}
