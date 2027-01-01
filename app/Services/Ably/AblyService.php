<?php

namespace App\Services\Ably;

use Ably\AblyRest;
use App\AnalyticsEngine\Broadcasting\AnalyticsUpdated;
use App\AnalyticsEngine\Query\AnalyticsAuthorizer;
use App\Models\Election\Election;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Teacher;
use RuntimeException;

/**
 * Ably token requests for the apps (GET v1/auth/ably-token).
 *
 * The token may only subscribe to the private channels routes/channels.php
 * would authorise for this user: their own notification channel, their own
 * per-branch action and progress channels, and their branch's election
 * results. It cannot publish: only the server publishes. (It used to be
 * "*": publish and subscribe on every channel, so any signed-in user could
 * read anyone's notifications in any school.)
 */
class AblyService
{
    private const SUBSCRIBE = ['subscribe', 'presence', 'history'];
    private const TTL_MS = 3600 * 1000;

    public function getAblyToken($authUser)
    {
        $key = config('broadcasting.connections.ably.key');
        if (empty($key)) {
            throw new RuntimeException('Ably is not configured (ABLY_KEY).');
        }

        $ably = new AblyRest(['key' => $key]);

        return $ably->auth->createTokenRequest([
            'clientId' => (string) $authUser->id,
            'capability' => $this->capability($authUser),
            'ttl' => self::TTL_MS,
        ]);
    }

    /** @return array<string, string[]> channel => operations */
    public function capability($user): array
    {
        $id = (string) $user->id;
        $branch = (string) $user->school_branch_id;

        $channels = match (true) {
            $user instanceof Student => [
                "private:App.Models.Student.{$id}",
                "private:schoolBranch.{$branch}.student.{$id}.actions",
            ],
            $user instanceof Teacher => [
                "private:App.Models.Teacher.{$id}",
            ],
            $user instanceof Schooladmin => array_merge(
                ["private:App.Models.Schooladmin.{$id}"],
                array_map(
                    fn ($suffix) => "private:schoolBranch.{$branch}.schoolAdmin.{$id}.{$suffix}",
                    ['actions', 'semesterTimetable', 'jobs', 'examTimetable', 'resitTimetable']
                ),
            ),
            default => [],
        };

        // A teacher keeps this token when they switch between their branches.
        $branches = $user instanceof Teacher
            ? $user->memberships()->current()->where('status', 'active')->pluck('school_branch_id')->all()
            : [$branch];

        foreach ($branches as $branchId) {
            foreach ($this->recentElectionIds((string) $branchId) as $electionId) {
                $channels[] = "private:election.results.{$branchId}.{$electionId}";
            }
        }

        // Live analytics, for admins who may read the matching reports.
        if (config('analytics.enabled') && config('analytics.publishing.enabled')) {
            foreach (app(AnalyticsAuthorizer::class)->liveScopes($user) as $scope) {
                $channels[] = 'private:' . AnalyticsUpdated::channel($scope);
            }
        }

        return array_fill_keys($channels, self::SUBSCRIBE);
    }

    /** Elections whose live results the user may follow (their branch, recent). */
    private function recentElectionIds(string $branch): array
    {
        if ($branch === '') {
            return [];
        }

        return Election::where('school_branch_id', $branch)
            ->where('updated_at', '>=', now()->subDays(30))
            ->orderByDesc('updated_at')
            ->limit(20)
            ->pluck('id')
            ->all();
    }
}
