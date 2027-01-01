<?php

namespace Tests\Unit\Analytics;

use App\AnalyticsEngine\Context\ContextData;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Enums\EventCategory;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Events\EventFactory;
use App\AnalyticsEngine\Events\InvalidAnalyticsEvent;
use App\AnalyticsEngine\Recorders\DatabaseRecorder;
use App\AnalyticsEngine\Storage\RowMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EventContractTest extends TestCase
{
    private function make(string $name = 'student.registered', array $properties = [], ...$more): AnalyticsEvent
    {
        return app(EventFactory::class)->make($name, $properties, new ContextData(tenantId: 'school-1', schoolBranchId: 'branch-1', source: 'laravel-api'), ...$more);
    }

    public function test_an_event_has_the_documented_fields_and_survives_the_wire_format(): void
    {
        $event = $this->make(properties: ['specialty_id' => 'sp-1']);
        $wire = $event->toArray();

        foreach (['event_id', 'event_name', 'event_category', 'event_version', 'occurred_at', 'received_at', 'tenant_id', 'school_branch_id', 'user_id', 'user_type', 'session_id', 'source', 'environment', 'application_version', 'trace_id', 'properties'] as $field) {
            $this->assertArrayHasKey($field, $wire);
        }
        $this->assertSame('people', $wire['event_category']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $wire['occurred_at']);
        $this->assertEquals($wire, AnalyticsEvent::fromArray(json_decode(json_encode($wire), true))->toArray());
    }

    #[DataProvider('invalidEvents')]
    public function test_invalid_events_are_refused(string $name, array $arguments): void
    {
        $this->expectException(InvalidAnalyticsEvent::class);
        $this->make($name, [], ...$arguments);
    }

    public static function invalidEvents(): array
    {
        return [
            'no module' => ['registered', []],
            'upper case' => ['Student.Registered', []],
            'version 0' => ['student.registered', ['version' => 0]],
            'id is no UUID' => ['student.registered', ['eventId' => 'abc']],
            'too old' => ['student.registered', ['occurredAt' => new \DateTimeImmutable('-30 days')]],
            'in the future' => ['student.registered', ['occurredAt' => new \DateTimeImmutable('+1 hour')]],
            'request without route' => ['http.request', ['category' => EventCategory::Http]],
        ];
    }

    public function test_secrets_and_personal_data_do_not_enter_the_properties(): void
    {
        $properties = json_encode($this->make(properties: [
            'password' => 'hunter2', 'api_token' => 'abcdef', 'nested' => ['card_number' => '4111111111111111', 'count' => 3],
            'note' => 'write to jane@example.com',
        ])->properties);

        foreach (['hunter2', 'abcdef', '4111111111111111', 'jane@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $properties);
        }
        $this->assertStringContainsString('"count":3', $properties);
    }

    public function test_statements_are_reduced_to_their_shape(): void
    {
        $shape = DatabaseRecorder::normalise("select * from `students` where `email` = 'a@b.c' and id in (1, 2,  3) and age > 42", 'mysql');

        $this->assertSame('select * from `students` where `email` = ? and id in (?) and age > ?', $shape);
        $this->assertSame($shape, DatabaseRecorder::normalise("select * from `students` where `email` = 'x' and id in (9, 8) and age > 7", 'mysql'));
        $this->assertSame('find students', DatabaseRecorder::normalise('{"find":"students","filter":{"email":"a@b.c"}}', 'mongodb'));
    }

    public function test_an_event_becomes_a_row_and_unknown_properties_are_kept(): void
    {
        $event = $this->make('http.request', ['method' => 'GET', 'route' => '/x', 'status' => 200, 'duration_ms' => 12.5, 'extra' => 'kept'], category: EventCategory::Http);
        $row = app(RowMapper::class)->row(Dataset::HttpRequests, json_encode($event->toArray()));

        $this->assertSame('/x', $row['route']);
        $this->assertSame(2, $row['latency_bucket']);
        $this->assertSame('{"extra":"kept"}', $row['properties']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3}$/', $row['occurred_at']);
    }
}
