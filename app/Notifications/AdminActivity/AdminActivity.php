<?php

namespace App\Notifications\AdminActivity;

/**
 * One thing an admin did (created, deleted, activated … something), worded
 * for the in-app notification other admins of the branch receive.
 *
 * The message starts with the :actor placeholder. Each recipient reads it
 * from their own point of view: the admin who did it reads "You deleted …",
 * everyone else reads "Fon Nathalie deleted …". Names of things are wrapped
 * in **…**, which the app shows in bold.
 *
 * Holds only scalars so it can be queued safely, even after the thing it
 * talks about has been deleted.
 */
class AdminActivity
{
    public const ACTOR = ':actor';

    /**
     * @param string      $type       Machine name, e.g. "department_deleted" (the app picks an icon from it).
     * @param string      $title      Short headline, e.g. "Department deleted".
     * @param string      $message    One or two sentences starting with :actor.
     * @param string|null $permission Admins need this permission (or the super admin role) to receive it.
     * @param array       $subject    What it is about: ['type' => 'department', 'id' => …, 'name' => …, 'count' => …].
     */
    public function __construct(
        public readonly string $type,
        public readonly string $title,
        public readonly string $message,
        public readonly ?string $permission = null,
        public readonly array $subject = [],
    ) {}

    /** The message for one reader: "You …" for the admin who did it, their name for everyone else. */
    public function messageFor(?string $actorName, bool $readerIsActor): string
    {
        $actor = $readerIsActor ? 'You' : (trim((string) $actorName) !== '' ? trim($actorName) : 'An administrator');

        return str_replace(self::ACTOR, $actor, $this->message);
    }

    /** Bold name, with a fallback so a message never reads "the ** department". */
    public static function name(?string $name, string $fallback = 'Untitled'): string
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) $name));
        $name = str_replace('**', '', $name);

        return '**' . ($name !== '' ? $name : $fallback) . '**';
    }

    /**
     * Bold, readable list of names: "**A**", "**A** and **B**",
     * "**A**, **B** and **C**", "**A**, **B**, **C** and 4 others".
     */
    public static function names(iterable $names, int $show = 3): string
    {
        $names = array_values(array_filter(array_map(
            fn($name) => trim((string) $name),
            is_array($names) ? $names : iterator_to_array($names)
        ), fn($name) => $name !== ''));

        $bold = array_map(fn($name) => self::name($name), $names);
        $total = count($bold);

        if ($total === 0) {
            return '';
        }
        if ($total === 1) {
            return $bold[0];
        }
        if ($total <= $show) {
            return implode(', ', array_slice($bold, 0, -1)) . ' and ' . $bold[$total - 1];
        }

        $rest = $total - $show;

        return implode(', ', array_slice($bold, 0, $show)) . ' and ' . $rest . ' ' . ($rest === 1 ? 'other' : 'others');
    }

    /** A person's display name: "name", else "first last". */
    public static function personName(?object $person): string
    {
        if (!$person) {
            return '';
        }
        $name = trim((string) ($person->name ?? ''));

        return $name !== '' ? $name : trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? ''));
    }

    /** "1 department", "3 departments". */
    public static function count(int $count, string $singular, ?string $plural = null): string
    {
        return $count . ' ' . ($count === 1 ? $singular : ($plural ?? $singular . 's'));
    }
}
