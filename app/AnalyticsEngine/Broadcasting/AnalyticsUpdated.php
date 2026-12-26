<?php

namespace App\AnalyticsEngine\Broadcasting;

use App\AnalyticsEngine\Query\AnalyticsScope;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** A new realtime snapshot of one scope: totals only, the same shape as the "realtime" report. */
class AnalyticsUpdated implements ShouldBroadcastNow
{
    public function __construct(public readonly AnalyticsScope $scope, public readonly array $snapshot) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(self::channel($this->scope));
    }

    public function broadcastAs(): string
    {
        return 'analytics.updated';
    }

    public function broadcastWith(): array
    {
        return ['scope' => ['level' => $this->scope->level, 'id' => $this->scope->id]] + $this->snapshot;
    }

    /** "analytics.platform", "analytics.tenant.{id}", "analytics.branch.{id}"; access: routes/channels.php */
    public static function channel(AnalyticsScope $scope): string
    {
        return 'analytics.' . $scope->level . ($scope->id === null ? '' : ".{$scope->id}");
    }
}
