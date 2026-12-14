<?php

namespace App\Services\Push;

use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Kreait\Firebase\Exception\Messaging\ServerError;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging;
use Kreait\Firebase\Messaging\RawMessageFromArray;
use RuntimeException;
use Throwable;

/**
 * Sends through FCM HTTP v1 (projects/{id}/messages:send), one request per
 * token. The SDK's sendMulticast()/sendAll() use the legacy batch endpoint,
 * which Google shut down, so they are not used.
 *
 * Error messages kept from here never contain the token or the
 * credentials: only FCM's error code and a fixed description.
 */
class FcmPushGateway implements PushGateway
{
    private ?Messaging $messaging = null;

    public function __construct(private readonly array $config) {}

    public function send(string $token, string $platform, PushMessage $message): PushResult
    {
        try {
            $response = $this->messaging()->send(new RawMessageFromArray($this->payload($token, $message)));
            return PushResult::sent($response['name'] ?? null);
        } catch (NotFound $e) {
            return PushResult::invalidToken('UNREGISTERED', 'The token is no longer registered.');
        } catch (InvalidMessage $e) {
            $code = $this->fcmErrorCode($e) ?? 'INVALID_ARGUMENT';
            // An INVALID_ARGUMENT that names the token means the token is
            // malformed; anything else is a message we built wrong.
            if (stripos($this->errorText($e), 'registration token') !== false) {
                return PushResult::invalidToken($code, 'The token is not a valid FCM registration token.');
            }
            return PushResult::failed($code, 'FCM rejected the message.');
        } catch (AuthenticationError $e) {
            $code = $this->fcmErrorCode($e) ?? 'AUTHENTICATION_ERROR';
            if ($code === 'SENDER_ID_MISMATCH') {
                return PushResult::invalidToken($code, 'The token belongs to another Firebase project.');
            }
            return PushResult::failed($code, 'FCM refused the service-account credentials (THIRD_PARTY_AUTH_ERROR or permissions).');
        } catch (QuotaExceeded $e) {
            return PushResult::retryable('QUOTA_EXCEEDED', 'FCM quota exceeded.');
        } catch (ServerUnavailable | ServerError $e) {
            return PushResult::retryable($this->fcmErrorCode($e) ?? 'UNAVAILABLE', 'FCM is unavailable.');
        } catch (ApiConnectionFailed $e) {
            return PushResult::retryable('CONNECTION_FAILED', 'Could not reach FCM.');
        } catch (MessagingException $e) {
            return PushResult::retryable($this->fcmErrorCode($e) ?? 'MESSAGING_ERROR', 'FCM returned an unexpected error.');
        } catch (RuntimeException $e) {
            // Bad or missing credentials (see FirebaseCredentials): the
            // message names the problem, never the value.
            return PushResult::failed('CONFIGURATION', $e->getMessage());
        } catch (Throwable $e) {
            return PushResult::retryable('UNEXPECTED', class_basename($e));
        }
    }

    /** The FCM v1 message. Exposed for tests. */
    public function payload(string $token, PushMessage $message): array
    {
        return [
            'token' => $token,
            'notification' => [
                'title' => $message->title,
                'body' => $message->body,
            ],
            'data' => $message->data,
            'android' => [
                'priority' => 'high',
                'ttl' => ((int) ($this->config['ttl_seconds'] ?? 86400)) . 's',
                'notification' => [
                    'channel_id' => $this->config['android_channel_id'] ?? 'sss-general',
                    'tag' => $message->notificationId,
                ],
            ],
            'apns' => [
                'headers' => [
                    'apns-priority' => '10',
                    'apns-collapse-id' => substr($message->notificationId, 0, 64),
                    'apns-expiration' => (string) (time() + (int) ($this->config['ttl_seconds'] ?? 86400)),
                ],
                'payload' => [
                    'aps' => ['sound' => 'default'],
                ],
            ],
        ];
    }

    protected function messaging(): Messaging
    {
        if ($this->messaging !== null) {
            return $this->messaging;
        }

        $credentials = FirebaseCredentials::parse($this->config['credentials'] ?? null);
        $projectId = $this->config['project_id'] ?: $credentials['project_id'];
        if ($projectId !== $credentials['project_id']) {
            throw new RuntimeException("FIREBASE_CREDENTIALS belongs to project {$credentials['project_id']}, but FCM_PROJECT_ID is {$projectId}.");
        }

        return $this->messaging = (new Factory())
            ->withServiceAccount($credentials)
            ->withProjectId($projectId)
            ->createMessaging();
    }

    private function fcmErrorCode(MessagingException $e): ?string
    {
        foreach ($e->errors()['error']['details'] ?? [] as $detail) {
            if (! empty($detail['errorCode'])) {
                return (string) $detail['errorCode'];
            }
        }
        $status = $e->errors()['error']['status'] ?? null;
        return $status ? (string) $status : null;
    }

    private function errorText(MessagingException $e): string
    {
        return (string) ($e->errors()['error']['message'] ?? '');
    }
}
