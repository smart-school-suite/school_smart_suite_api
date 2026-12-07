<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Hall\HallPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Hall\HallController;


Route::post('/create', [HallController::class, 'createHall'])->name("create.hall")->middleware(AdminCan::of(HallPermissions::CREATE));
Route::delete('delete/{hallId}', [HallController::class, 'deleteHall'])->name("delete.hall")->middleware(AdminCan::of(HallPermissions::DELETE));
Route::put('update/{hallId}', [HallController::class, 'updateHall'])->name("update.hall")->middleware(AdminCan::of(HallPermissions::UPDATE));
Route::get('/', [HallController::class, 'getAllHalls'])->name("get.hall")->middleware(AdminCan::of(HallPermissions::VIEW));
Route::patch('/bulk-update', [HallController::class, 'bulkUpdateHall'])->name("bulk.update.hall")->middleware(AdminCan::of(HallPermissions::UPDATE));
Route::post('/bulk-delete', [HallController::class, 'bulkDeleteHall'])->name("bulk.delete.hall")->middleware(AdminCan::of(HallPermissions::DELETE));
Route::post('/bulk-activate', [HallController::class, 'bulkActivateHall'])->name("bulk.activate.hall")->middleware(AdminCan::of(HallPermissions::UPDATE));
Route::post('/bulk-deactivate', [HallController::class, 'bulkDeactivateHall'])->name("bulk.deactivate.hall")->middleware(AdminCan::of(HallPermissions::UPDATE));
Route::get('/active', [HallController::class, 'getActiveHalls'])->name("get.active.hall")->middleware(AdminCan::of(HallPermissions::VIEW));
Route::post('/{hallId}/activate', [HallController::class, 'activateHall'])->name("activate.hall")->middleware(AdminCan::of(HallPermissions::UPDATE));
Route::post('/{hallId}/deactivate', [HallController::class, 'deactivateHall'])->name("deactivate.hall")->middleware(AdminCan::of(HallPermissions::UPDATE));
Route::get("/{hallId}", [HallController::class, "getHallDetails"])->name("hall.details")->middleware(AdminCan::of(HallPermissions::VIEW));
Route::post("/import", [HallController::class, "importHall"])->name("import.hall")->middleware(AdminCan::of(HallPermissions::CREATE));
