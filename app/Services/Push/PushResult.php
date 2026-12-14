<?php

namespace App\Services\Push;

/** The outcome of sending one push to one device token. */
final class PushResult
{
    public const SENT = 'sent';
    /** FCM says the token is no longer valid (UNREGISTERED, malformed): delete it. */
    public const INVALID_TOKEN = 'invalid_token';
    /** Worth retrying later: timeout, 5xx, quota. */
    public const RETRYABLE = 'retryable';
    /** Will fail again: bad credentials, rejected message. */
    public const FAILED = 'failed';

    private function __construct(
        public readonly string $status,
        public readonly ?string $messageId = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
    ) {}

    public static function sent(?string $messageId): self
    {
        return new self(self::SENT, $messageId);
    }

    public static function invalidToken(string $code, string $message): self
    {
        return new self(self::INVALID_TOKEN, null, $code, $message);
    }

    public static function retryable(string $code, string $message): self
    {
        return new self(self::RETRYABLE, null, $code, $message);
    }

    public static function failed(string $code, string $message): self
    {
        return new self(self::FAILED, null, $code, $message);
    }
}
