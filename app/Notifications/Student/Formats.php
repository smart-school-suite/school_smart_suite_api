<?php

namespace App\Notifications\Student;

use App\Models\Schoolbranches;
use Carbon\Carbon;
use Throwable;

/** How amounts and dates read in student notifications. */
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

    /** For tests. */
    public static function forget(): void
    {
        self::$currencies = [];
    }
}
