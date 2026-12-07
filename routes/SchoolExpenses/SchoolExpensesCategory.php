<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\SchoolExpense\SchoolExpenseCategoryPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SchoolExpense\SchoolExpenseCategoryController;

Route::post('/', [SchoolExpenseCategoryController::class, 'createCategory'])
    ->name('expense-categories.store')
    ->middleware(AdminCan::of(SchoolExpenseCategoryPermissions::CREATE));

Route::get('/', [SchoolExpenseCategoryController::class, 'getCategory'])
    ->name('expense-categories.index')
    ->middleware(AdminCan::of(SchoolExpenseCategoryPermissions::VIEW));

Route::put('/{categoryId}', [SchoolExpenseCategoryController::class, 'updateCategory'])
    ->name('expense-categories.update')
    ->middleware(AdminCan::of(SchoolExpenseCategoryPermissions::UPDATE));

Route::delete('/{categoryId}', [SchoolExpenseCategoryController::class, 'deleteCategory'])
    ->name('expense-categories.destroy')
    ->middleware(AdminCan::of(SchoolExpenseCategoryPermissions::DELETE));
