<?php

namespace App\AnalyticsEngine\Query;

use InvalidArgumentException;

/**
 * Whose data a query covers: the platform, one university (tenant_id, a
 * school) or one of its branches (school_branch_id).
 *
 * A scope says what is asked for, not that it is allowed: AnalyticsAuthorizer decides that.
 */
final readonly class AnalyticsScope
{
    public const PLATFORM = 'platform';
    public const TENANT = 'tenant';
    public const BRANCH = 'branch';

    private function __construct(public string $level, public ?string $id = null) {}

    public static function platform(): self
    {
        return new self(self::PLATFORM);
    }

    public static function tenant(string $schoolId): self
    {
        return new self(self::TENANT, self::validId($schoolId));
    }

    public static function branch(string $schoolBranchId): self
    {
        return new self(self::BRANCH, self::validId($schoolBranchId));
    }

    /** "platform", "tenant:{id}" or "branch:{id}": used in Redis keys and channel names. */
    public function key(): string
    {
        return $this->id === null ? $this->level : "{$this->level}:{$this->id}";
    }

    public static function fromKey(string $key): self
    {
        [$level, $id] = array_pad(explode(':', $key, 2), 2, '');

        return match ($level) {
            self::PLATFORM => self::platform(),
            self::TENANT => self::tenant($id),
            self::BRANCH => self::branch($id),
            default => throw new InvalidArgumentException("Unknown analytics scope [{$key}]."),
        };
    }

    private static function validId(string $id): string
    {
        // An empty id would silently mean "records without a tenant".
        if (! preg_match('/^[\w.:\-]{1,64}$/', $id)) {
            throw new InvalidArgumentException('Invalid analytics scope id.');
        }

        return $id;
    }
}
