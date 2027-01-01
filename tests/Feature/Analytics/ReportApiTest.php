<?php

namespace Tests\Feature\Analytics;

use App\AnalyticsEngine\Broadcasting\AnalyticsPublisher;
use App\AnalyticsEngine\Broadcasting\AnalyticsUpdated;
use App\AnalyticsEngine\Context\ContextData;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\EventCategory;
use App\AnalyticsEngine\Events\EventFactory;
use App\AnalyticsEngine\Query\AnalyticsAuthorizer;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Query\HistoryRepository;
use App\AnalyticsEngine\Storage\StoreUnavailable;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use App\Models\Edumanageadmin;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\Ably\AblyService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\Concerns\UsesAnalyticsRedis;
use Tests\TestCase;

/** Who may read what, and how Redis and ClickHouse (a stand-in here) are combined. */
class ReportApiTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers, UsesAnalyticsRedis;

    private MockInterface $history;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        DB::table('school_branches')->insert(['id' => 'branch-9', 'school_id' => 'school-9', 'name' => 'Other', 'abbreviation' => 'OT']);
        $this->enableAnalyticsRedis(['analytics.query.cache_live_ttl' => 0]);
        $this->history = $this->mock(HistoryRepository::class);
        $this->countingSince(time() - 2 * 86400);
        $this->requests('branch-1', 'school-1', 3);
        $this->requests('branch-2', 'school-1', 2);
        $this->requests('branch-9', 'school-9', 7);
    }

    private function countingSince(int $epoch): void
    {
        // Counters belong to the epoch, so an earlier one takes its counters along.
        $connection = app(AnalyticsRedis::class)->connection();
        $prefix = config('database.redis.options.prefix');
        $old = $connection->command('get', ['analytics:live:epoch']);
        $new = ($epoch - 10) * 1000;
        foreach ($old ? $connection->command('zRange', ["analytics:live:manifest@{$old}", 0, -1, true]) : ['#' => INF] as $key => $expires) {
            $renamed = str_replace("@{$old}", "@{$new}", $key);
            if ($key !== '#') {
                $connection->command('rename', [substr($key, strlen($prefix)), substr($renamed, strlen($prefix))]);
            }
            $connection->command('zAdd', ["analytics:live:manifest@{$new}", $expires === INF ? '+inf' : $expires, $renamed]);
        }
        $connection->command('set', ['analytics:live:epoch', $new]);
        $connection->command('set', ['analytics:live:since', $epoch]);
    }

    private function requests(string $branch, string $school, int $count, string $user = 'u'): void
    {
        app(EventBuffer::class)->append(array_map(fn ($n) => app(EventFactory::class)->make('http.request',
            ['method' => 'GET', 'route' => "/api/{$branch}", 'status' => $n === 1 ? 500 : 200, 'duration_ms' => 40],
            new ContextData($school, $branch, $user . $n, 'student', application: 'web'), EventCategory::Http), range(1, $count)));
    }

    private function permit(string $admin = 'adm-1'): Schooladmin
    {
        DB::table('permission_categories')->insertOrIgnore(['id' => 'cat-1', 'title' => 'x', 'description' => 'x']);
        DB::table('permissions')->insertOrIgnore(['uuid' => 'perm-1', 'name' => AnalyticsAuthorizer::BRANCH_PERMISSION, 'guard_name' => 'schooladmin', 'permission_category_id' => 'cat-1']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = Schooladmin::find($admin);
        $user->givePermissionTo(app(PermissionRegistrar::class)->getPermissionClass()::findByName(AnalyticsAuthorizer::BRANCH_PERMISSION, 'schooladmin'));

        return $user;
    }

    private function platformAdmin(bool $listed): Edumanageadmin
    {
        // The migrations create app_admin, the model reads edumanage_admin.
        if (! Schema::hasTable('edumanage_admin')) {
            Schema::create('edumanage_admin', function (Blueprint $table) {
                $table->string('id')->primary();
                foreach (['name', 'email', 'phone_number', 'profile_picture', 'password'] as $column) {
                    $table->string($column)->nullable();
                }
                $table->timestamps();
            });
        }
        $admin = Edumanageadmin::create(['name' => 'Root', 'email' => 'root@example.com', 'password' => 'x']);
        config(['analytics.access.platform_admin_ids' => $listed ? [$admin->id] : []]);
        $this->useTokenOf($admin);

        return $admin;
    }

    /** A real token, for models that are not Authenticatable. */
    private function useTokenOf(object $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('test')->plainTextToken);
    }

    public function test_a_branch_admin_reads_only_their_branch(): void
    {
        $this->permit();
        $this->signIn('schooladmin', 'adm-1');

        $this->getJson('/api/v1/analytics/branch/overview?period=1h')->assertOk()
            ->assertJsonPath('data.scope', ['level' => 'branch', 'id' => 'branch-1'])
            ->assertJsonPath('data.totals.requests', 3)->assertJsonPath('data.totals.server_errors', 1)
            ->assertJsonPath('data.totals.active_users.5', 3)->assertJsonPath('meta.complete', true);
        $this->getJson('/api/v1/analytics/branch/statuses')->assertNotFound();

        foreach (['branches/branch-2/overview', 'branches/branch-9/overview', 'tenant/overview', 'tenants/school-1/overview', 'tenants/school-9/overview', 'platform/overview'] as $path) {
            $this->getJson("/api/v1/analytics/{$path}?period=1h&school_branch_id=branch-1")->assertForbidden();
        }
    }

    public function test_without_the_permission_or_as_another_kind_of_user_nothing_is_readable(): void
    {
        $paths = ['branch/overview', 'branches/branch-1/realtime', 'tenant/users', 'platform/overview'];
        foreach ([Schooladmin::find('adm-1'), Student::find('stu-1'), Teacher::find('tea-1')] as $user) {
            $this->useTokenOf($user);
            foreach ($paths as $path) {
                $this->getJson("/api/v1/analytics/{$path}")->assertForbidden();
            }
        }
        $this->platformAdmin(listed: false);
        foreach ($paths as $path) {
            $this->getJson("/api/v1/analytics/{$path}")->assertForbidden();
        }
    }

    public function test_guests_are_turned_away(): void
    {
        $this->getJson('/api/v1/analytics/platform/overview')->assertUnauthorized();
    }

    public function test_a_listed_school_admin_reads_their_university_and_no_other(): void
    {
        config(['analytics.access.tenant_admin_ids' => ['adm-1']]);
        $this->signIn('schooladmin', 'adm-1');

        $this->getJson('/api/v1/analytics/tenant/overview?period=1h')->assertOk()->assertJsonPath('data.totals.requests', 5);
        $this->getJson('/api/v1/analytics/branches/branch-2/overview?period=1h')->assertOk()->assertJsonPath('data.totals.requests', 2);
        $this->getJson('/api/v1/analytics/branches/branch-9/overview')->assertForbidden();
        $this->getJson('/api/v1/analytics/tenants/school-9/overview')->assertForbidden();
        $this->getJson('/api/v1/analytics/platform/overview')->assertForbidden();

        $branches = $this->getJson('/api/v1/analytics/tenant/branches?period=1h')->assertOk()->json('data.branches');
        $this->assertSame([['branch-1', 'Main', 3], ['branch-2', 'Annex', 2]], array_map(fn ($row) => [$row['id'], $row['name'], $row['requests']], $branches));
        $this->getJson('/api/v1/analytics/tenant/tenants')->assertUnprocessable();
    }

    public function test_a_listed_app_admin_reads_the_platform(): void
    {
        $this->platformAdmin(listed: true);
        $this->getJson('/api/v1/analytics/platform/overview?period=1h')->assertOk()->assertJsonPath('data.totals.requests', 12);
        $this->assertCount(2, $this->getJson('/api/v1/analytics/platform/tenants?period=1h')->assertOk()->json('data.tenants'));
        $this->getJson('/api/v1/analytics/tenants/school-9/overview?period=1h')->assertOk()->assertJsonPath('data.totals.requests', 7);
        $this->getJson('/api/v1/analytics/platform/system')->assertOk()->assertJsonPath('data.buffers.http_requests.length', 12);
        $realtime = $this->getJson('/api/v1/analytics/platform/realtime')->assertOk()->json('data');
        $this->assertSame(12, $realtime['last_5_minutes']['requests']);
        $this->assertStringNotContainsString('u1', json_encode($realtime));
    }

    public function test_only_platform_admins_see_the_health_of_the_engine(): void
    {
        $this->getJson('/api/v1/analytics/health')->assertUnauthorized();
        $this->permit();
        $this->signIn('schooladmin', 'adm-1');
        $this->getJson('/api/v1/analytics/health')->assertForbidden();
        $this->platformAdmin(listed: false);
        $this->getJson('/api/v1/analytics/health')->assertForbidden();
        $this->platformAdmin(listed: true);
        $health = $this->getJson('/api/v1/analytics/health')->assertOk();
        $this->assertSame(12, $health->json('data.metrics.datasets.http_requests.waiting'));
        $this->assertStringNotContainsString('school-1', $health->getContent());
    }

    public function test_older_data_comes_from_clickhouse_and_is_added_once(): void
    {
        $this->permit();
        $this->signIn('schooladmin', 'adm-1');
        // Redis began counting two hours ago: before that, ClickHouse answers.
        $epoch = Bucket::Hour->floor(time()) - 7200;
        $this->countingSince($epoch);
        $this->history->shouldReceive('counters')->once()
            ->withArgs(fn ($group, $scope, $from, $to, $bucket) => $group === 'http' && $scope->key() === 'branch:branch-1' && $to === $epoch && $bucket === Bucket::Hour)
            ->andReturn([$epoch - 3600 => ['http_total' => 100, 'http_us' => 100 * 40000]]);
        $this->history->shouldReceive('breakdown')->andReturn([]);

        $response = $this->getJson('/api/v1/analytics/branch/requests?period=7d')->assertOk();
        $response->assertJsonPath('data.totals.requests', 103)->assertJsonPath('data.totals.average_ms', 40);
        $this->assertSame($response->json('meta.sources.series.clickhouse.to'), $response->json('meta.sources.series.redis.from'));
        $this->assertSame(103, array_sum(array_column($response->json('data.series'), 'requests')));
    }

    public function test_a_report_says_when_a_store_is_missing(): void
    {
        $this->permit();
        $this->signIn('schooladmin', 'adm-1');
        $this->history->shouldReceive('counters', 'breakdown')->andThrow(new StoreUnavailable('down'));
        $this->getJson('/api/v1/analytics/branch/requests?period=7d')->assertOk()
            ->assertJsonPath('meta.complete', false)->assertJsonPath('meta.unavailable', ['clickhouse']);

        app(\App\AnalyticsEngine\Support\CircuitBreaker::class)->trip();
        $this->getJson('/api/v1/analytics/branch/requests?period=7d')->assertStatus(503);
    }

    public function test_a_repeated_question_is_answered_from_the_cache_of_its_own_scope(): void
    {
        config(['analytics.query.cache_live_ttl' => 60, 'analytics.access.tenant_admin_ids' => ['adm-1']]);
        $this->signIn('schooladmin', 'adm-1');
        $path = '/api/v1/analytics/branches/%s/overview?from=' . gmdate('Y-m-d\TH:00:00\Z', time() - 3600) . '&interval=hour';
        $this->getJson(sprintf($path, 'branch-1'))->assertJsonPath('data.totals.requests', 3);
        $this->requests('branch-1', 'school-1', 1);
        $this->getJson(sprintf($path, 'branch-1'))->assertJsonPath('data.totals.requests', 3);
        $this->getJson(sprintf($path, 'branch-2'))->assertJsonPath('data.totals.requests', 2);
    }

    public function test_bad_questions_are_refused(): void
    {
        $this->permit();
        $this->signIn('schooladmin', 'adm-1');
        foreach (['period=9y', 'interval=second', 'limit=1000', 'from=now', 'from=2020-01-01'] as $query) {
            $this->getJson("/api/v1/analytics/branch/overview?{$query}")->assertUnprocessable();
        }
    }

    public function test_updates_are_published_per_scope_and_only_when_something_changed(): void
    {
        config(['analytics.publishing.enabled' => true]);
        Carbon::setTestNow(now());
        Event::fake([AnalyticsUpdated::class]);
        $publisher = app(AnalyticsPublisher::class);

        $this->assertSame(6, $publisher->publish()); // platform, two schools, three branches
        Event::assertDispatched(AnalyticsUpdated::class, fn ($event) => $event->broadcastOn()->name === 'private-analytics.branch.branch-1' && in_array('last_5_minutes', $event->broadcastWith()['changed'], true) && ! str_contains(json_encode($event->broadcastWith()), 'requests":'));

        $this->assertSame(0, $publisher->publish());
        $this->requests('branch-9', 'school-9', 1);
        $this->assertSame(3, $publisher->publish()); // platform, school-9, branch-9

        // Another server does not publish the same again while this one leads.
        $this->assertSame(0, $this->app->make(AnalyticsPublisher::class)->publish());
    }

    public function test_ably_tokens_open_only_the_channels_the_user_may_read(): void
    {
        config(['analytics.publishing.enabled' => true]);
        $admin = Schooladmin::find('adm-1');
        $channels = function () use (&$admin) {
            return array_values(array_filter(array_keys(app(AblyService::class)->capability($admin)), fn ($name) => str_contains($name, 'analytics')));
        };
        $this->assertSame([], $channels());
        $admin = $this->permit();
        $this->assertSame(['private:analytics.branch.branch-1'], $channels());
        config(['analytics.access.tenant_admin_ids' => ['adm-1']]);
        $this->assertSame(['private:analytics.branch.branch-1', 'private:analytics.tenant.school-1'], $channels());

        $this->signIn('student', 'stu-1');
        $this->getJson('/api/v1/analytics/ably-token')->assertForbidden();
        $this->assertFalse(app(AnalyticsAuthorizer::class)->allows(null, AnalyticsScope::platform()));
    }
}
