<?php

namespace Tests\Concerns;

use App\Services\Push\PushGateway;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;

/** Records pushes instead of calling FCM; results can be set per token. */
class FakePushGateway implements PushGateway
{
    /** @var array<int, array{token: string, platform: string, message: PushMessage}> */
    public array $sent = [];

    /** @var array<string, PushResult|callable> */
    public array $results = [];

    public function send(string $token, string $platform, PushMessage $message): PushResult
    {
        $this->sent[] = compact('token', 'platform', 'message');
        $result = $this->results[$token] ?? PushResult::sent('projects/test/messages/' . count($this->sent));
        return is_callable($result) ? $result() : $result;
    }

    public function tokens(): array
    {
        return array_column($this->sent, 'token');
    }
}
