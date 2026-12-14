<?php

namespace Tests\Unit\Push;

use App\Services\Push\FirebaseCredentials;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** FIREBASE_CREDENTIALS arrives from Infisical as one string, not a file. */
class FirebaseCredentialsTest extends TestCase
{
    private const KEY = "-----BEGIN PRIVATE KEY-----\nMIIEsecretsecret\n-----END PRIVATE KEY-----\n";

    private function account(): array
    {
        return [
            'type' => 'service_account', 'project_id' => 'smartschoolsuite-60e0b', 'private_key_id' => 'abc',
            'private_key' => self::KEY, 'client_email' => 'firebase-adminsdk@smartschoolsuite-60e0b.iam.gserviceaccount.com',
        ];
    }

    public function test_the_json_document_itself(): void
    {
        $this->assertSame(self::KEY, FirebaseCredentials::parse(json_encode($this->account()))['private_key']);
    }

    public function test_pretty_printed_json(): void
    {
        $this->assertSame('smartschoolsuite-60e0b', FirebaseCredentials::parse(json_encode($this->account(), JSON_PRETTY_PRINT))['project_id']);
    }

    public function test_json_whose_private_key_newlines_were_unescaped_by_the_export(): void
    {
        // What a dotenv export can produce: real line breaks inside the key.
        $mangled = str_replace('\n', "\n", json_encode($this->account(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->assertSame(self::KEY, FirebaseCredentials::parse($mangled)['private_key']);
    }

    public function test_base64_encoded_json(): void
    {
        $this->assertSame('smartschoolsuite-60e0b', FirebaseCredentials::parse(base64_encode(json_encode($this->account())))['project_id']);
    }

    public function test_a_file_path_for_local_development(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($path, json_encode($this->account()));
        try {
            $this->assertSame('service_account', FirebaseCredentials::parse($path)['type']);
        } finally {
            unlink($path);
        }
    }

    public function test_errors_never_contain_the_secret(): void
    {
        $account = $this->account();
        unset($account['client_email']);

        foreach (['', '{not json ' . self::KEY, json_encode($account), json_encode(['type' => 'authorized_user'] + $this->account())] as $value) {
            try {
                FirebaseCredentials::parse($value);
                $this->fail('Expected an error.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('FIREBASE_CREDENTIALS', $e->getMessage());
                $this->assertStringNotContainsString('MIIEsecret', $e->getMessage());
            }
        }
    }
}
