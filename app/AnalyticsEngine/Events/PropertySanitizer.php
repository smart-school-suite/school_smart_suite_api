<?php

namespace App\AnalyticsEngine\Events;

/**
 * Makes event properties safe to store: plain JSON values, bounded in number,
 * depth and size, without credentials or contact details.
 *
 * A safety net, not a licence: events should carry ids and numbers only.
 */
class PropertySanitizer
{
    /** Keys removed whatever their value, compared without case, "_" or "-". */
    private const FORBIDDEN = '/(password|passwd|passphrase|secret|token|apikey|authorization|cookie|credential|privatekey|otp$|^otp|^pin$|cvv|cvc|cardnumber|^pan$|iban|accountnumber|email|phone|^address|homeaddress|dateofbirth|birthdate|^dob$|^name$|firstname|lastname|fullname|username|nationalid|passport)/';

    public function clean(array $properties): array
    {
        $clean = $this->cleanArray($properties, 1);

        if (strlen((string) json_encode($clean)) > config('analytics.events.max_bytes')) {
            return ['_truncated' => true];
        }

        return $clean;
    }

    /** Replaces what looks like a credential or contact detail inside free text. */
    public function redact(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace("\0", '', $text);
        $text = preg_replace([
            '/[\w.+-]+@[\w-]+\.[\w.-]+/u',
            '/\bBearer\s+\S+/i',
            '/\beyJ[\w-]+\.[\w-]+\.[\w-]*/',
            '/\b\d+\|[A-Za-z0-9]{40,}\b/',   // Sanctum tokens
            '/\b\d(?:[ -]?\d){11,18}\b/',    // card-like numbers
        ], '[redacted]', $text) ?? '[unreadable]';

        return mb_substr($text, 0, config('analytics.events.max_string'));
    }

    private function cleanArray(array $values, int $depth): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            if (count($clean) >= config('analytics.events.max_properties')) {
                $clean['_truncated'] = true;
                break;
            }
            if (is_string($key)) {
                if (preg_match(self::FORBIDDEN, strtolower(str_replace(['_', '-', ' '], '', $key)))) {
                    continue;
                }
                $key = mb_substr(mb_scrub($key, 'UTF-8'), 0, 64);
            }

            if (is_array($value)) {
                if ($depth < config('analytics.events.max_depth')) {
                    $clean[$key] = $this->cleanArray($value, $depth + 1);
                }
                continue;
            }
            $clean[$key] = match (true) {
                is_string($value) => $this->redact($value),
                is_float($value) => is_finite($value) ? $value : null,
                is_int($value), is_bool($value), $value === null => $value,
                $value instanceof \BackedEnum => $value->value,
                $value instanceof \DateTimeInterface => $value->format(DATE_ATOM),
                // Models and other objects could hold anything: keep only that one was there.
                default => '[object]',
            };
        }

        return $clean;
    }
}
