<?php

use App\Support\Authorization\AdminCan;
use App\Http\Controllers\Notification\NotificationController;
use Illuminate\Support\Facades\Route;

   Route::get('/notifications', [NotificationController::class, 'getNotifications'])->name('notification.getAll')->middleware(AdminCan::anyone());
   Route::post('/notificaiton/read', [NotificationController::class, 'readAllNofications'])->name('notification.readAll')->middleware(AdminCan::anyone());
   Route::post('/notification/{notificationId}/read', [NotificationController::class, 'markNotificationAsRead'])->name('notification.read')->middleware(AdminCan::anyone());
   Route::delete('/notifications', [NotificationController::class, 'deleteAllNotifications'])->name('notification.deleteAll')->middleware(AdminCan::anyone());
   Route::delete('/notification/{notificationId}', [NotificationController::class, 'deleteNotification'])->name('notification.delete')->middleware(AdminCan::anyone());
   Route::post('/notification/register/device', [NotificationController::class, 'registerDevice'])->name('notification.registerDevice')->middleware(AdminCan::anyone());
   Route::post('/test-notification/{actorId}', [NotificationController::class, 'testNotification'])->middleware(AdminCan::platform());

