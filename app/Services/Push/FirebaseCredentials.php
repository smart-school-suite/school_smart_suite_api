<?php

namespace App\Services\Push;

use RuntimeException;

/**
 * Turns the FIREBASE_CREDENTIALS value into a service-account array.
 *
 * Production keeps the whole service-account JSON in Infisical as one
 * secret, so it reaches PHP as a string, never as a file. Accepted forms:
 *   - the JSON document itself (also when an export turned the "\n" escapes
 *     in private_key into real line breaks);
 *   - the JSON document, base64-encoded;
 *   - a path to a JSON file (local development only).
 *
 * The value is never written to disk, logged or put in an exception
 * message: errors name only what is wrong with it.
 */
final class FirebaseCredentials
{
    private const REQUIRED_KEYS = ['type', 'project_id', 'private_key', 'client_email'];

    /** @return array<string, string> */
    public static function parse(?string $value): array
    {
        $value = trim((string) $value);
        if ($value === '') {
            throw new RuntimeException('FIREBASE_CREDENTIALS is not set.');
        }

        $credentials = self::decode($value);
        if ($credentials === null) {
            throw new RuntimeException('FIREBASE_CREDENTIALS is not a service-account JSON document, base64-encoded JSON or a readable JSON file.');
        }

        $missing = array_values(array_filter(self::REQUIRED_KEYS, fn ($key) => empty($credentials[$key])));
        if ($missing !== []) {
            throw new RuntimeException('FIREBASE_CREDENTIALS is missing: ' . implode(', ', $missing) . '.');
        }
        if ($credentials['type'] !== 'service_account') {
            throw new RuntimeException('FIREBASE_CREDENTIALS is not a service account (type must be "service_account").');
        }

        return $credentials;
    }

    private static function decode(string $value): ?array
    {
        if (str_starts_with($value, '{')) {
            return self::json($value)
                // Some dotenv exports unescape "\n" inside private_key into
                // real line breaks, which JSON does not allow in a string.
                ?? self::json((string) preg_replace_callback(
                    '/("private_key"\s*:\s*")(.*?)(")/s',
                    fn ($m) => $m[1] . str_replace(["\r\n", "\n", "\r"], '\n', $m[2]) . $m[3],
                    $value
                ));
        }

        $decoded = base64_decode($value, true);
        if ($decoded !== false && str_starts_with(ltrim($decoded), '{')) {
            return self::json($decoded);
        }

        if (strlen($value) < 4096 && ! str_contains($value, "\n") && is_file($value) && is_readable($value)) {
            return self::json((string) file_get_contents($value));
        }

        return null;
    }

    private static function json(string $value): ?array
    {
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }
}
