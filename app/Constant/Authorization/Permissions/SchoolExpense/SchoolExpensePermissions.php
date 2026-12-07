<?php

namespace App\Constant\Authorization\Permissions\SchoolExpense;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SchoolExpensePermissions extends PermissionGroup
{
    protected const RESOURCE = 'school_expense';
    protected const LABEL = 'School Expenses';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Expenses the school records.';

    public const VIEW = 'school_expense.view';
    public const CREATE = 'school_expense.create';
    public const UPDATE = 'school_expense.update';
    public const DELETE = 'school_expense.delete';
}
