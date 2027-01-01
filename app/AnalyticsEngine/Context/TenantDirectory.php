<?php

namespace App\AnalyticsEngine\Context;

use App\AnalyticsEngine\Support\AnalyticsRedis;
use App\Models\Schoolbranches;
use Throwable;

/** Which university (school) a branch belongs to. Remembered in this process and in Redis. */
class TenantDirectory
{
    private const TTL = 3600;

    /** @var array<string, string> */
    private array $known = [];

    public function __construct(private readonly AnalyticsRedis $redis) {}

    /** The school of a branch, or null when the branch does not exist. */
    public function tenantOf(string $branchId): ?string
    {
        if (isset($this->known[$branchId])) {
            return $this->known[$branchId];
        }

        $school = $this->remembered($branchId);
        if ($school === null) {
            $school = Schoolbranches::whereKey($branchId)->value('school_id');
            if ($school === null || $school === '') {
                return null; // Not remembered: the branch may be created next.
            }
            $this->remember($branchId, (string) $school);
        }

        // Bounded: a worker lives long and sees every branch.
        if (count($this->known) >= 5000) {
            $this->known = [];
        }

        return $this->known[$branchId] = (string) $school;
    }

    private function remembered(string $branchId): ?string
    {
        if (config('analytics.driver') !== 'redis') {
            return null;
        }
        try {
            return $this->redis->connection()->command('get', [$this->redis->key('cache', 'tenant', $branchId)]) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    private function remember(string $branchId, string $schoolId): void
    {
        if (config('analytics.driver') !== 'redis') {
            return;
        }
        try {
            $this->redis->connection()->command('setex', [$this->redis->key('cache', 'tenant', $branchId), self::TTL, $schoolId]);
        } catch (Throwable) {
            // Only a cache.
        }
    }
}
