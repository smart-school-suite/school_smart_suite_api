<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\ActivationCode\ActivationCodePermissions;
use App\Http\Controllers\ActivationCode\ActivationCodeTransactionController;
use Illuminate\Support\Facades\Route;

Route::get("/", [ActivationCodeTransactionController::class, "getActivationCodeTransactions"])->name("activationCode.transactions")->middleware(AdminCan::of(ActivationCodePermissions::VIEW));
