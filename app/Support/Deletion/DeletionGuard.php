<?php

namespace App\Support\Deletion;

use App\Exceptions\AppException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps records that other data depends on from being deleted, and says
 * why in plain words.
 *
 *   DeletionGuard::refuseIfUsed('Science', [
 *       'student' => DB::table('students')->where('specialty_id', $id)->count(),
 *       'semester' => ...,
 *   ], 'Move the students to another specialty first.');
 */
class DeletionGuard
{
    /**
     * Throws a 409 naming what still uses the record when any count is
     * above zero. Labels are singular nouns; they are pluralised here.
     */
    public static function refuseIfUsed(string $name, array $uses, string $hint = ''): void
    {
        $used = collect($uses)->filter(fn ($count) => $count > 0);
        if ($used->isEmpty()) {
            return;
        }

        $list = $used->map(fn ($count, $label) => self::count($count, $label))->values()->all();
        throw new AppException(
            "{$name} is still in use and cannot be deleted.",
            409,
            'Still In Use',
            trim("{$name} still has " . self::sentence($list) . ', so it cannot be deleted. ' . $hint)
        );
    }

    /** Throws a 409 for records that are never deleted, whatever their state. */
    public static function refuse(string $message, string $title, string $description): void
    {
        throw new AppException($message, 409, $title, $description);
    }

    /** Rows in $table whose $column equals $id (optionally for one school branch). */
    public static function countWhere(string $table, string $column, string|array $ids, ?string $branchId = null): int
    {
        $query = DB::table($table)->whereIn($column, (array) $ids);
        if ($branchId !== null) {
            $query->where('school_branch_id', $branchId);
        }
        return $query->count();
    }

    /** True when the error, or one it wraps, is a foreign key refusing a delete. */
    public static function isForeignKeyViolation(?Throwable $e): bool
    {
        for (; $e; $e = $e->getPrevious()) {
            if ($e instanceof QueryException) {
                $message = strtolower($e->getMessage());
                if (str_contains($message, 'foreign key constraint')) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The answer to a delete the database refused because other records use it. */
    public static function inUseResponseFields(): array
    {
        return [
            'message' => 'This record is still used by other records and cannot be deleted.',
            'title' => 'Still In Use',
            'description' => 'Other records (for example results, payments or timetables) still depend on it, so it cannot be deleted. Remove or move those first.',
        ];
    }

    private static function count(int $count, string $label): string
    {
        return $count . ' ' . ($count === 1 ? $label : self::plural($label));
    }

    private static function plural(string $label): string
    {
        $words = explode(' ', $label);
        $last = array_pop($words);
        $last = match (true) {
            str_ends_with($last, 'y') && !preg_match('/[aeiou]y$/', $last) => substr($last, 0, -1) . 'ies',
            str_ends_with($last, 's'), str_ends_with($last, 'ch'), str_ends_with($last, 'sh') => $last . 'es',
            default => $last . 's',
        };
        return implode(' ', [...$words, $last]);
    }

    private static function sentence(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);
        return implode(', ', $items) . ' and ' . $last;
    }
}
