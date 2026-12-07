<?php

namespace App\Events\Actions;

use App\Models\Schooladmin;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Queue\ShouldQueue;

class AdminActionEvent implements ShouldBroadcast, ShouldQueue
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    protected array $permissions = [];
    protected array $roles = [];
    protected string $schoolBranchId;
    protected string $feature;
    protected string $action;
    protected $authAdmin;
    protected $data;
    protected  $message;

    public function __construct(array $options)
    {
        $this->schoolBranchId = $options['schoolBranch'] ?? $options['school_branch_id'];
        $this->feature        = $options['feature'];
        $this->action         = $options['action'] ?? $options['feature'];
        $this->message        = $options['message'] ?? 'Action performed';

        $this->permissions    = $options['permissions'] ?? [];
        $this->roles          = $options['roles'] ?? [];
        $this->data           = $options['data'] ?? [];
        $this->authAdmin      = $options['authAdmin'] ?? auth('schooladmin')->user();

        $this->authAdmin      = $this->authAdmin ?? throw new \InvalidArgumentException('authAdmin is required');
    }

    public function broadcastOn(): array
    {
        $admins = Schooladmin::where('school_branch_id', $this->schoolBranchId)
            ->when($this->authAdmin, fn($q) => $q->where('id', '!=', $this->authAdmin->id))
            ->get();

        return $admins->filter(fn($admin) => $this->isEligibleAdmin($admin))
            ->map(fn($admin) => new PrivateChannel(
                "schoolBranch.{$this->schoolBranchId}.schoolAdmin.{$admin->id}.action"
            ))
            ->all();
    }

    /**
     * An administrator receives the event when they hold every permission it
     * lists (super admins hold them all). The "roles" option is kept in the
     * payload for clients, but access is decided by permissions alone.
     */
    protected function isEligibleAdmin($admin): bool
    {
        foreach ($this->permissions as $permission) {
            if (!$admin->can($permission)) {
                return false;
            }
        }

        return true;
    }

    public function broadcastWith(): array
    {
        return [
            'feature'             => $this->feature,
            'message'             => $this->message,
            'data'                => $this->data,
            'allowed_roles'       => $this->roles,
            'allowed_permissions' => $this->permissions,
            'school_branch_id'    => $this->schoolBranchId,
            'timestamp'           => now()->toDateTimeString(),
        ];
    }

    public function broadcastAs(): string
    {
        return $this->feature;
    }
}
