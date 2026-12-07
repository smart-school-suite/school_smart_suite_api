<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Promotion\PromotionPermissions;
use App\Http\Middleware\IdentifyTenant;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Student\StudentPromotionController;
Route::middleware([IdentifyTenant::class, 'auth:sanctum'])->post('/promote-student', [StudentpromotionController::class, 'promoteStudent'])->middleware(AdminCan::of(PromotionPermissions::MANAGE));
