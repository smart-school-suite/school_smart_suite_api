<?php

namespace App\Constant\Authorization\Permissions\SchoolExpense;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SchoolExpenseCategoryPermissions extends PermissionGroup
{
    protected const RESOURCE = 'school_expense_category';
    protected const LABEL = 'School Expense Categories';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Categories school expenses are grouped under.';

    public const VIEW = 'school_expense_category.view';
    public const CREATE = 'school_expense_category.create';
    public const UPDATE = 'school_expense_category.update';
    public const DELETE = 'school_expense_category.delete';
}
