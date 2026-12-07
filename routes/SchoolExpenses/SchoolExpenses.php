<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\SchoolExpense\SchoolExpensePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SchoolExpense\SchoolExpenseController;


Route::post('/', [SchoolExpenseController::class, 'createExpense'])
    ->name('expenses.store')
    ->middleware(AdminCan::of(SchoolExpensePermissions::CREATE));

Route::get('/', [SchoolExpenseController::class, 'getExpenses'])
    ->name('expenses.index')
    ->middleware(AdminCan::of(SchoolExpensePermissions::VIEW));

Route::get('/{expenseId}', [SchoolExpenseController::class, 'getExpensesDetails'])
    ->name('expenses.show')
    ->middleware(AdminCan::of(SchoolExpensePermissions::VIEW));

Route::put('/{expenseId}', [SchoolExpenseController::class, 'updateExpense'])
    ->name('expenses.update')
    ->middleware(AdminCan::of(SchoolExpensePermissions::UPDATE));

Route::delete('/{expenseId}', [SchoolExpenseController::class, 'deleteExpense'])
    ->name('expenses.destroy')
    ->middleware(AdminCan::of(SchoolExpensePermissions::DELETE));

Route::post('/bulk-delete', [SchoolExpenseController::class, 'bulkDeleteSchoolExpenses'])
    ->name('expenses.bulk-delete')
    ->middleware(AdminCan::of(SchoolExpensePermissions::DELETE));

Route::patch('/bulk-update', [SchoolExpenseController::class, 'bulkUpdateSchoolExpenses'])
    ->name('expenses.bulk-update')
    ->middleware(AdminCan::of(SchoolExpensePermissions::UPDATE));
