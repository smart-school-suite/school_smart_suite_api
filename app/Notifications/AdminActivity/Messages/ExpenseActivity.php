<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Constant\Authorization\Permissions\SchoolExpense\SchoolExpensePermissions;
use App\Models\SchoolExpenses;
use App\Models\Schoolbranches;
use App\Notifications\AdminActivity\AdminActivity;
use Carbon\Carbon;
use Throwable;

class ExpenseActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'expense';
    }

    protected static function permission(): ?string
    {
        return SchoolExpensePermissions::VIEW;
    }

    protected static function one(?string $name): string
    {
        return 'the expense ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['expenses_category_id' => 'category', 'amount' => 'amount', 'date' => 'date', 'description' => 'description'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'created' => 'It is now included in your expense reports.',
            'deleted' => $many ? 'They no longer count towards your expense totals.' : 'It no longer counts towards your expense totals.',
            'updated' => 'Your expense reports now use the new figures.',
            default => null,
        };
    }

    public static function created(?string $id, ?string $name): AdminActivity
    {
        $activity = parent::created($id, $name);

        return new AdminActivity(
            type: $activity->type,
            title: 'New expense recorded',
            message: str_replace(':actor created the expense', ':actor recorded a new expense:', $activity->message),
            permission: $activity->permission,
            subject: $activity->subject,
        );
    }

    /** "50,000 XAF – Stationery, 5 Dec 2026". */
    public static function label(SchoolExpenses $expense): string
    {
        $amount = number_format((float) $expense->amount, 0, '.', ',');
        $currency = static::currency($expense->school_branch_id);
        $category = $expense->relationLoaded('schoolexpensescategory')
            ? $expense->schoolexpensescategory
            : $expense->schoolexpensescategory()->first();

        $label = trim($amount . ' ' . $currency);
        if ($category?->name) {
            $label .= ' – ' . trim($category->name);
        }
        try {
            if ($expense->date) {
                $label .= ', ' . Carbon::parse($expense->date)->format('j M Y');
            }
        } catch (Throwable) {
            // An unreadable date is left out of the label.
        }

        return $label;
    }

    private static function currency(?string $schoolBranchId): string
    {
        static $cache = [];
        if (!$schoolBranchId) {
            return '';
        }

        return $cache[$schoolBranchId] ??= (string) (Schoolbranches::where('id', $schoolBranchId)
            ->with('school.country')
            ->first()?->school?->country?->currency ?? '');
    }
}
