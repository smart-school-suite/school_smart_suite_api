<?php

namespace App\AnalyticsEngine\Broadcasting;

use App\AnalyticsEngine\Query\AnalyticsScope;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Tells the dashboards of one scope that its numbers changed, and which parts.
 * They fetch the numbers themselves ("realtime" report), so a message that is
 * missed, repeated or late does no harm. With ANALYTICS_PUBLISH_PAYLOAD=snapshot
 * the message holds the report itself.
 */
class AnalyticsUpdated implements ShouldBroadcastNow
{
    public function __construct(public readonly AnalyticsScope $scope, public readonly array $payload) {}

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
        return ['scope' => ['level' => $this->scope->level, 'id' => $this->scope->id]] + $this->payload;
    }

    /** "analytics.platform", "analytics.tenant.{id}", "analytics.branch.{id}"; access: routes/channels.php */
    public static function channel(AnalyticsScope $scope): string
    {
        return 'analytics.' . $scope->level . ($scope->id === null ? '' : ".{$scope->id}");
    }
}
