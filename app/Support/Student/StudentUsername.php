<?php

namespace App\Support\Student;

use App\Models\Student;

/**
 * A student's or teacher's own username: letters, numbers, dots, underscores
 * and emoji.
 *
 * Length is counted in what a person sees as one character (a grapheme), so
 * "👩🏽‍💻" counts once although it is several code points. The students app
 * applies the same rules (utils/profileEdit.js) before it sends a change.
 */
class StudentUsername
{
    public const MIN_LENGTH = 3;

    public const MAX_LENGTH = 30;

    /** The students.username column holds at most this many code points. */
    public const MAX_CODE_POINTS = 150;

    /** A single emoji: a pictograph, flag or keycap, with its modifiers and joined parts. */
    private const EMOJI = '/^(?:\p{Extended_Pictographic}|\p{Regional_Indicator}|[0-9#*]\x{FE0F}?\x{20E3})'
        .'[\p{Extended_Pictographic}\p{Emoji_Modifier}\p{Regional_Indicator}\x{200D}\x{FE0F}\x{20E3}\x{E0020}-\x{E007F}]*$/u';

    public static function normalize(string $username): string
    {
        // strtolower only touches ASCII, so emoji pass through unchanged.
        return strtolower(trim($username));
    }

    /**
     * The username split into graphemes, or null when it is not valid UTF-8.
     *
     * A small splitter rather than PCRE's \X, which (before PCRE2 10.43)
     * joins emoji that merely sit side by side. It covers what a username may
     * hold: marks and variation selectors, skin tones, zero-width joiners,
     * flag pairs and tag sequences extend the character before them. The app
     * uses the same steps (utils/profileEdit.js).
     */
    public static function graphemes(string $username): ?array
    {
        $codePoints = preg_split('//u', $username, -1, PREG_SPLIT_NO_EMPTY);
        if ($codePoints === false) {
            return null;
        }
        $graphemes = [];
        $joinNext = false;
        foreach ($codePoints as $cp) {
            $last = count($graphemes) - 1;
            $isFlagHalf = preg_match('/^\p{Regional_Indicator}$/u', $cp) === 1;
            $extends = $last >= 0 && (
                $joinNext
                || preg_match('/^[\p{M}\p{Emoji_Modifier}\x{200D}\x{E0020}-\x{E007F}]$/u', $cp) === 1
                || ($isFlagHalf && preg_match('/^\p{Regional_Indicator}$/u', $graphemes[$last]) === 1)
            );
            if ($extends) {
                $graphemes[$last] .= $cp;
            } else {
                $graphemes[] = $cp;
            }
            $joinNext = $cp === "\u{200D}";
        }

        return $graphemes;
    }

    /** The first rule a (normalized) username breaks, as a message, or null. */
    public static function problem(string $username): ?string
    {
        $graphemes = self::graphemes($username);
        if ($graphemes === null) {
            return 'Use only letters, numbers, dots, underscores and emoji.';
        }
        if (count($graphemes) < self::MIN_LENGTH) {
            return 'Your username needs at least 3 characters.';
        }
        if (count($graphemes) > self::MAX_LENGTH || mb_strlen($username, 'UTF-8') > self::MAX_CODE_POINTS) {
            return 'Your username can be at most 30 characters.';
        }
        foreach ($graphemes as $g) {
            if (! preg_match('/^[a-z0-9._]$/', $g) && ! preg_match(self::EMOJI, $g)) {
                return 'Use only letters, numbers, dots, underscores and emoji.';
            }
        }
        if (in_array($graphemes[0], ['.', '_'], true)) {
            return 'Start your username with a letter, number or emoji.';
        }

        return null;
    }

    /**
     * Whether another student (or teacher, with $model) already has exactly this username. The column's
     * collation can treat different emoji as equal (utf8mb4_unicode_ci weighs
     * every emoji the same), so the database only narrows the candidates and
     * the exact comparison happens here.
     */
    public static function isTaken(string $username, ?string $ignoreId = null, string $model = Student::class): bool
    {
        return $model::query()
            ->whereRaw('LOWER(username) = ?', [$username])
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->pluck('username')
            ->contains(fn ($other) => self::normalize((string) $other) === $username);
    }
}
