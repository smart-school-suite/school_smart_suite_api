<?php

namespace App\AnalyticsEngine\Context;

use App\Constant\System\Guards;
use App\Models\Edumanageadmin;
use App\Models\Parents;
use App\Models\Schooladmin;
use App\Models\Schoolbranches;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * The context of whatever is running now. In a request it comes from the
 * authenticated user and from the branch IdentifyTenant resolved, never from
 * anything the client sent. In a queued job it is the context the job was
 * dispatched in, carried in the payload (JobRecorder).
 *
 * Reads only what is already in memory: it never runs a query.
 */
class AnalyticsContext
{
    /** @var array<array{string, ContextData}> Jobs being processed; nested when a job runs another synchronously. */
    private array $jobs = [];

    public function __construct(private readonly TraceContext $trace) {}

    public function current(): ContextData
    {
        if ($this->jobs !== []) {
            return end($this->jobs)[1];
        }
        $request = app()->bound('request') && ! $this->inConsole() ? app('request') : null;

        return $request ? $this->fromRequest($request) : new ContextData(source: 'laravel-console', traceId: $this->trace->current());
    }

    public function enterJob(string $job, ContextData $context): void
    {
        $this->jobs[] = [$job, $context];
    }

    public function currentJob(): ?string
    {
        return $this->jobs === [] ? null : end($this->jobs)[0];
    }

    public function leaveJob(): void
    {
        array_pop($this->jobs);
    }

    public function fromRequest(Request $request): ContextData
    {
        $user = $this->authenticatedUser($request);
        $branch = $request->attributes->get('currentSchool');

        return new ContextData(
            tenantId: $branch instanceof Schoolbranches ? self::id($branch->school_id) : null,
            schoolBranchId: $branch instanceof Schoolbranches ? self::id($branch->id) : self::id($user?->school_branch_id),
            userId: $user ? self::id($user->getKey()) : null,
            userType: $user ? self::userType($user) : null,
            sessionId: $this->sessionId($user),
            source: 'laravel-api',
            application: $this->application($request),
            applicationVersion: $this->applicationVersion($request),
            traceId: $this->trace->current($request),
        );
    }

    /** Context fields for a given user, for code that runs before the user is signed in. */
    public static function forUser(object $user): array
    {
        return [
            'userId' => self::id($user->getKey()),
            'userType' => self::userType($user),
            'schoolBranchId' => self::id($user->school_branch_id ?? null),
            'tenantId' => null,
        ];
    }

    public static function userType(object $user): string
    {
        return match (true) {
            $user instanceof Schooladmin => Guards::SCHOOL_ADMIN,
            $user instanceof Student => Guards::STUDENT,
            $user instanceof Teacher => Guards::TEACHER,
            $user instanceof Edumanageadmin => Guards::APP_ADMIN,
            $user instanceof Parents => 'parent',
            default => 'unknown',
        };
    }

    private function authenticatedUser(Request $request): ?object
    {
        try {
            // hasUser() only looks at a user the request already loaded.
            return Auth::guard()->hasUser() ? Auth::guard()->user() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** API clients have no session; the access token plays that part. Only a hash of its id is kept. */
    private function sessionId(?object $user): ?string
    {
        $token = $user && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        $id = $token instanceof \Illuminate\Database\Eloquent\Model ? $token->getKey() : null;

        return $id ? 's_' . substr(hash_hmac('sha256', (string) $id, (string) config('app.key')), 0, 24) : null;
    }

    private function application(Request $request): string
    {
        $value = strtolower((string) $request->headers->get(config('analytics.http.application_header')));

        return in_array($value, config('analytics.http.applications', []), true) ? $value : 'unknown';
    }

    private function applicationVersion(Request $request): ?string
    {
        $value = (string) $request->headers->get(config('analytics.http.version_header'));

        return preg_match('/^\d{1,4}(\.\d{1,5}){0,3}(-[a-z0-9.]{1,16})?$/i', $value) ? $value : null;
    }

    private function inConsole(): bool
    {
        return app()->runningInConsole() && ! app()->runningUnitTests();
    }

    private static function id(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
