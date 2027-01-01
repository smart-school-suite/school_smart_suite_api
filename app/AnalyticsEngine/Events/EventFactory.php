<?php

namespace App\AnalyticsEngine\Events;

use App\AnalyticsEngine\Context\ContextData;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Enums\EventCategory;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/** Turns a name, properties and context into a valid, normalised AnalyticsEvent. */
class EventFactory
{
    public const NAME = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/';
    private const IDENTIFIER = '/^[\w.:\-]{1,64}$/';
    private const LABEL = '/^[\w.:\-+ ]{1,64}$/';

    public function __construct(private readonly PropertySanitizer $sanitizer) {}

    /** @throws InvalidAnalyticsEvent */
    public function make(
        string $name,
        array $properties,
        ContextData $context,
        ?EventCategory $category = null,
        int $version = 1,
        ?string $eventId = null,
        ?DateTimeInterface $occurredAt = null,
        bool $critical = false,
        bool $redeliverable = false,
    ): AnalyticsEvent {
        if (strlen($name) > 100 || ! preg_match(self::NAME, $name)) {
            throw new InvalidAnalyticsEvent("Invalid event name [{$this->excerpt($name)}]: use lower-case segments such as \"examination.published\".");
        }
        if ($version < 1 || $version > 65535) {
            throw new InvalidAnalyticsEvent("Invalid version for event [{$name}]: {$version}.");
        }
        if ($eventId !== null && ! Str::isUuid($eventId)) {
            throw new InvalidAnalyticsEvent("Invalid event id for [{$name}]: a UUID is required.");
        }

        $utc = new DateTimeZone('UTC');
        $receivedAt = DateTimeImmutable::createFromInterface(Carbon::now())->setTimezone($utc);
        $occurredAt = $occurredAt ? DateTimeImmutable::createFromInterface($occurredAt)->setTimezone($utc) : $receivedAt;
        $age = $receivedAt->getTimestamp() - $occurredAt->getTimestamp();
        if ($age > config('analytics.events.max_age_seconds') || -$age > config('analytics.events.max_future_seconds')) {
            throw new InvalidAnalyticsEvent("Event [{$name}] occurred outside the accepted period.");
        }
        // Within the tolerated skew the sender's clock runs ahead; nothing happens later than it arrives.
        $occurredAt = min($occurredAt, $receivedAt);

        $category ??= EventCategory::forName($name);
        $properties = $this->sanitizer->clean($properties);
        DatasetRules::check(Dataset::forCategory($category), $name, $properties);

        return new AnalyticsEvent(
            eventId: strtolower($eventId ?? (string) Str::uuid7()),
            eventName: $name,
            category: $category,
            version: $version,
            occurredAt: $occurredAt,
            receivedAt: $receivedAt,
            tenantId: $this->identifier($context->tenantId, 'tenant_id', $name),
            schoolBranchId: $this->identifier($context->schoolBranchId, 'school_branch_id', $name),
            userId: $this->identifier($context->userId, 'user_id', $name),
            userType: $this->label($context->userType),
            sessionId: $this->label($context->sessionId),
            source: $this->label($context->source) ?? 'unknown',
            environment: $this->label((string) app()->environment()) ?? 'unknown',
            application: $this->label($context->application),
            applicationVersion: $this->label($context->applicationVersion),
            traceId: $this->label($context->traceId),
            properties: $properties,
            critical: $critical,
            redeliverable: $critical || $redeliverable || $eventId !== null,
        );
    }

    /**
     * An event another service sent in the wire format. The caller resolves the
     * tenant: tenant_id in the payload is ignored.
     *
     * @throws InvalidAnalyticsEvent
     */
    public function fromExternal(array $data, string $source, ?string $tenantId, ?string $branchId): AnalyticsEvent
    {
        foreach (['event_id', 'event_name', 'occurred_at'] as $field) {
            if (! is_string($data[$field] ?? null) || $data[$field] === '') {
                throw new InvalidAnalyticsEvent("The field [{$field}] is required.");
            }
        }
        foreach (['user_id', 'user_type', 'session_id', 'application_version', 'trace_id'] as $field) {
            if (isset($data[$field]) && ! is_string($data[$field])) {
                throw new InvalidAnalyticsEvent("The field [{$field}] must be a string.");
            }
        }
        if (isset($data['properties']) && ! is_array($data['properties'])) {
            throw new InvalidAnalyticsEvent('The field [properties] must be an object.');
        }
        if (isset($data['event_version']) && ! is_int($data['event_version'])) {
            throw new InvalidAnalyticsEvent('The field [event_version] must be an integer.');
        }
        // An offset is required: a bare local time would be stored hours off.
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $data['occurred_at'])) {
            throw new InvalidAnalyticsEvent('The field [occurred_at] must be an ISO 8601 time with an offset.');
        }
        try {
            $occurredAt = new DateTimeImmutable($data['occurred_at']);
        } catch (Throwable) {
            throw new InvalidAnalyticsEvent('The field [occurred_at] is not a valid time.');
        }

        return $this->make(
            name: $data['event_name'],
            properties: $data['properties'] ?? [],
            context: new ContextData(
                tenantId: $tenantId,
                schoolBranchId: $branchId,
                userId: $data['user_id'] ?? null,
                userType: $data['user_type'] ?? null,
                sessionId: $data['session_id'] ?? null,
                source: $source,
                applicationVersion: $data['application_version'] ?? null,
                traceId: $data['trace_id'] ?? null,
            ),
            version: $data['event_version'] ?? 1,
            eventId: $data['event_id'],
            occurredAt: $occurredAt,
        );
    }

    private function identifier(?string $value, string $field, string $event): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! preg_match(self::IDENTIFIER, $value)) {
            throw new InvalidAnalyticsEvent("Invalid {$field} for event [{$event}].");
        }

        return $value;
    }

    /** Low-value descriptive fields: dropped when malformed instead of losing the event. */
    private function label(?string $value): ?string
    {
        return $value !== null && preg_match(self::LABEL, $value) ? $value : null;
    }

    private function excerpt(string $value): string
    {
        return mb_substr(mb_scrub($value, 'UTF-8'), 0, 60);
    }
}
