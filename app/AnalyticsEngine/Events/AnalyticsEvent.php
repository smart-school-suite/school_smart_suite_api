<?php

namespace App\AnalyticsEngine\Events;

use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Enums\EventCategory;
use DateTimeImmutable;
use DateTimeZone;

/**
 * One analytics event: the contract shared by everything that writes, buffers,
 * stores and reads analytics (docs/analytics.md, "Event contract").
 *
 * Built by EventFactory, which validates and cleans it. Holds plain values
 * only, never models.
 */
final readonly class AnalyticsEvent
{
    public function __construct(
        public string $eventId,
        public string $eventName,
        public EventCategory $category,
        public int $version,
        public DateTimeImmutable $occurredAt,
        public DateTimeImmutable $receivedAt,
        public ?string $tenantId,
        public ?string $schoolBranchId,
        public ?string $userId,
        public ?string $userType,
        public ?string $sessionId,
        public string $source,
        public string $environment,
        public ?string $application,
        public ?string $applicationVersion,
        public ?string $traceId,
        public array $properties,
        /** Must not be lost: takes the durable path, is never shed. */
        public bool $critical = false,
        /** May arrive more than once, so its id is remembered (config dedupe_ttl). */
        public bool $redeliverable = false,
    ) {}

    public function dataset(): Dataset
    {
        return Dataset::forCategory($this->category);
    }

    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    /** The wire format: what is buffered in Redis and accepted over HTTP. */
    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'event_name' => $this->eventName,
            'event_category' => $this->category->value,
            'event_version' => $this->version,
            'occurred_at' => self::formatTime($this->occurredAt),
            'received_at' => self::formatTime($this->receivedAt),
            'tenant_id' => $this->tenantId,
            'school_branch_id' => $this->schoolBranchId,
            'user_id' => $this->userId,
            'user_type' => $this->userType,
            'session_id' => $this->sessionId,
            'source' => $this->source,
            'environment' => $this->environment,
            'application' => $this->application,
            'application_version' => $this->applicationVersion,
            'trace_id' => $this->traceId,
            'properties' => $this->properties,
        ];
    }

    /** Rebuilds an event this application serialised with toArray(). */
    public static function fromArray(array $data, bool $critical = false, bool $redeliverable = false): self
    {
        $utc = new DateTimeZone('UTC');

        return new self(
            $data['event_id'], $data['event_name'], EventCategory::from($data['event_category']), (int) $data['event_version'],
            new DateTimeImmutable($data['occurred_at'], $utc), new DateTimeImmutable($data['received_at'], $utc),
            $data['tenant_id'], $data['school_branch_id'], $data['user_id'], $data['user_type'], $data['session_id'],
            $data['source'], $data['environment'], $data['application'], $data['application_version'], $data['trace_id'],
            $data['properties'], $critical, $redeliverable,
        );
    }

    public static function formatTime(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
