<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Parent\ParentPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Parent\ParentController;

Route::get('/', [ParentController::class, 'getAllParents'])
    ->name('parents.index')
    ->middleware(AdminCan::of(ParentPermissions::VIEW));

Route::post('/', [ParentController::class, 'createParent'])->name('parents.create')->middleware(AdminCan::of(ParentPermissions::CREATE));


Route::get('/{parentId}', [ParentController::class, 'getParentDetails'])
    ->name('parents.show')
    ->middleware(AdminCan::of(ParentPermissions::VIEW));

Route::put('/{parentId}', [ParentController::class, 'updateParent'])
    ->name('parents.update')
    ->middleware(AdminCan::of(ParentPermissions::UPDATE));

Route::delete('/{parentId}', [ParentController::class, 'deleteParent'])
    ->name('parents.destroy')
    ->middleware(AdminCan::of(ParentPermissions::DELETE));

Route::post('/bulk-delete', [ParentController::class, 'bulkDeleteParents'])
    ->name('parents.bulk-delete')
    ->middleware(AdminCan::of(ParentPermissions::DELETE));

Route::patch('/bulk-update', [ParentController::class, 'BulkUpdateParents'])
    ->name('parents.bulk-update')
    ->middleware(AdminCan::of(ParentPermissions::UPDATE));
Route::post("/import", [ParentController::class, "importParents"])->name("import.parent")->middleware(AdminCan::of(ParentPermissions::CREATE));
