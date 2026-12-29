<?php

namespace Tests\Unit\Push;

use App\Services\Push\FcmPushGateway;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Messaging;
use Mockery;
use PHPUnit\Framework\TestCase;

/** How FCM's answers are turned into keep / delete / retry decisions. */
class FcmPushGatewayTest extends TestCase
{
    private const CONFIG = ['credentials' => null, 'project_id' => 'smartschoolsuite-60e0b', 'android_channel_id' => 'sss-general', 'ttl_seconds' => 3600];

    protected function tearDown(): void
    {
        Mockery::close();
    }

    private function message(): PushMessage
    {
        return new PushMessage('9b2f…-uuid', 'Results are out', 'Your CA results are available.', ['notification_id' => '9b2f…-uuid', 'type' => 'exam_results_available', 'exam_id' => 'exam-9'], 'exams');
    }

    /** A gateway whose SDK client throws $error (or returns a message name). */
    private function gateway(?\Throwable $error = null, array &$sent = []): FcmPushGateway
    {
        $messaging = Mockery::mock(Messaging::class);
        $expectation = $messaging->shouldReceive('send');
        $error
            ? $expectation->andThrow($error)
            : $expectation->andReturnUsing(function ($message) use (&$sent) {
                $sent[] = $message->jsonSerialize();
                return ['name' => 'projects/smartschoolsuite-60e0b/messages/1'];
            });

        return new class(self::CONFIG, $messaging) extends FcmPushGateway {
            public function __construct(array $config, private Messaging $fake)
            {
                parent::__construct($config);
            }

            protected function messaging(): Messaging
            {
                return $this->fake;
            }
        };
    }

    private function fcmError(string $code, string $message): array
    {
        return ['error' => ['code' => 400, 'message' => $message, 'status' => 'INVALID_ARGUMENT', 'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $code]]]];
    }

    public function test_the_message_has_the_shape_the_apps_expect(): void
    {
        $sent = [];
        $result = $this->gateway(null, $sent)->send('device-token', 'android', $this->message());

        $this->assertSame(PushResult::SENT, $result->status);
        $this->assertSame('projects/smartschoolsuite-60e0b/messages/1', $result->messageId);
        $payload = $sent[0];
        $this->assertSame('device-token', $payload['token']);
        $this->assertSame(['title' => 'Results are out', 'body' => 'Your CA results are available.'], $payload['notification']);
        $this->assertSame('9b2f…-uuid', $payload['data']['notification_id']);
        $this->assertSame('sss-general', $payload['android']['notification']['channel_id']);
        $this->assertSame('3600s', $payload['android']['ttl']);
        $this->assertSame('high', $payload['android']['priority']);
        $this->assertSame('default', $payload['android']['notification']['sound']);
        $this->assertSame('PRIORITY_HIGH', $payload['android']['notification']['notification_priority']);
        $this->assertSame('default', $payload['apns']['payload']['aps']['sound']);
        foreach ($payload['data'] as $value) {
            $this->assertIsString($value, 'FCM data values must be strings');
        }
    }

    public function test_an_unregistered_token_is_reported_invalid(): void
    {
        $this->assertSame(PushResult::INVALID_TOKEN, $this->gateway(new NotFound('Requested entity was not found.'))->send('t', 'android', $this->message())->status);
    }

    public function test_a_malformed_token_is_reported_invalid_but_a_bad_message_is_not(): void
    {
        $badToken = (new InvalidMessage('bad'))->withErrors($this->fcmError('INVALID_ARGUMENT', 'The registration token is not a valid FCM registration token'));
        $badMessage = (new InvalidMessage('bad'))->withErrors($this->fcmError('INVALID_ARGUMENT', 'Invalid value at message.data'));

        $this->assertSame(PushResult::INVALID_TOKEN, $this->gateway($badToken)->send('t', 'android', $this->message())->status);
        $this->assertSame(PushResult::FAILED, $this->gateway($badMessage)->send('t', 'android', $this->message())->status);
    }

    public function test_a_token_from_another_firebase_project_fails_without_being_dropped_and_bad_credentials_are_our_problem(): void
    {
        $mismatch = (new AuthenticationError('x'))->withErrors($this->fcmError('SENDER_ID_MISMATCH', 'SenderId mismatch'));
        $auth = (new AuthenticationError('x'))->withErrors($this->fcmError('THIRD_PARTY_AUTH_ERROR', 'auth'));

        // Wrong FIREBASE_CREDENTIALS look like this for every device: a
        // failure (counted, so a really stale token still goes), not a delete.
        $result = $this->gateway($mismatch)->send('t', 'ios', $this->message());
        $this->assertSame([PushResult::FAILED, 'SENDER_ID_MISMATCH'], [$result->status, $result->errorCode]);
        $result = $this->gateway($auth)->send('t', 'ios', $this->message());
        $this->assertSame([PushResult::FAILED, 'THIRD_PARTY_AUTH_ERROR'], [$result->status, $result->errorCode]);
    }

    public function test_outages_and_quota_are_retried(): void
    {
        $this->assertSame(PushResult::RETRYABLE, $this->gateway(new ServerUnavailable('down'))->send('t', 'android', $this->message())->status);
        $this->assertSame(PushResult::RETRYABLE, $this->gateway(new QuotaExceeded('slow down'))->send('t', 'android', $this->message())->status);
    }

    public function test_missing_credentials_fail_without_calling_fcm(): void
    {
        $result = (new FcmPushGateway(self::CONFIG))->send('t', 'android', $this->message());

        $this->assertSame([PushResult::FAILED, 'CONFIGURATION'], [$result->status, $result->errorCode]);
        $this->assertSame('FIREBASE_CREDENTIALS is not set.', $result->errorMessage);
    }
}
