<?php

namespace App\Notifications\Student;

use App\Models\Schoolbranches;
use Carbon\Carbon;
use Throwable;

/** How amounts and dates read in student and teacher notifications. */
final class Formats
{
    /** @var array<string, string> branch id => currency code */
    private static array $currencies = [];

    /** "XAF 25,000" (no decimals unless there are some). */
    public static function money(float|int|string|null $amount, ?string $branchId): string
    {
        $amount = (float) $amount;
        $decimals = fmod($amount, 1.0) === 0.0 ? 0 : 2;
        $currency = self::currency($branchId);
        $number = number_format($amount, $decimals);

        return $currency === '' ? $number : "{$currency} {$number}";
    }

    /** "1 Oct 2026". */
    public static function date(mixed $date): ?string
    {
        if (empty($date)) {
            return null;
        }
        try {
            return Carbon::parse($date)->format('j M Y');
        } catch (Throwable) {
            return null;
        }
    }

    public static function currency(?string $branchId): string
    {
        if (! $branchId) {
            return '';
        }
        if (! array_key_exists($branchId, self::$currencies)) {
            $currency = Schoolbranches::with('school.country')->find($branchId)?->school?->country?->currency;
            self::$currencies[$branchId] = is_string($currency) && $currency !== 'N/A' ? $currency : '';
        }
        return self::$currencies[$branchId];
    }

    /** An exam type's name; "First Semester Exam resit" for its resits. */
    public static function examName(?object $examType, string $kind = 'exam'): string
    {
        $name = trim((string) ($examType?->exam_name ?? ''));
        if ($name === '') {
            return $kind === 'resit' ? 'Resit exams' : 'Exams';
        }
        return $kind === 'resit' && stripos($name, 'resit') === false ? "{$name} resit" : $name;
    }

    /** Plain text start of rich text, for a notification body. */
    public static function excerpt(?string $html, int $length = 160): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/li|\/h[1-6])\b[^>]*>/i', ' ', (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)) . '…' : $text;
    }

    /** For tests. */
    public static function forget(): void
    {
        self::$currencies = [];
    }
}
