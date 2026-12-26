<?php

namespace App\AnalyticsEngine\Context;

/** Who and what an event belongs to. */
final readonly class ContextData
{
    private const FIELDS = ['tenantId', 'schoolBranchId', 'userId', 'userType', 'sessionId', 'source', 'application', 'applicationVersion', 'traceId'];

    public function __construct(
        public ?string $tenantId = null,
        public ?string $schoolBranchId = null,
        public ?string $userId = null,
        public ?string $userType = null,
        public ?string $sessionId = null,
        public ?string $source = null,
        public ?string $application = null,
        public ?string $applicationVersion = null,
        public ?string $traceId = null,
    ) {}

    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn ($value) => $value !== null);
    }

    public static function fromArray(array $data): self
    {
        return new self(...array_intersect_key($data, array_flip(self::FIELDS)));
    }
}
