<?php

use App\Http\Controllers\Notification\NotificationController;
use App\Http\Controllers\Notification\PushDeviceController;
use Illuminate\Support\Facades\Route;

/*
| Notification routes shared by students, teachers and school admins. Each
| guard's file includes this under its own prefix and route-name prefix;
| the controller works on the signed-in user only.
*/

// In-app notifications
Route::get('/notifications', [NotificationController::class, 'getNotifications'])->name('notification.getAll');
Route::get('/notifications/feed', [NotificationController::class, 'feed'])->name('notification.feed');
Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notification.unreadCount');
Route::post('/notification/read', [NotificationController::class, 'readAllNofications'])->name('notification.readAll');
Route::post('/notifications/read', [NotificationController::class, 'readAllNofications'])->name('notification.readAllPlural');
// The ones the user has seen (the app marks them as they scroll into view).
Route::post('/notifications/mark-read', [NotificationController::class, 'markManyAsRead'])->name('notification.readMany');
Route::post('/notification/{notificationId}/read', [NotificationController::class, 'markNotificationAsRead'])->name('notification.read');
Route::delete('/notifications', [NotificationController::class, 'deleteAllNotifications'])->name('notification.deleteAll');
Route::delete('/notification/{notificationId}', [NotificationController::class, 'deleteNotification'])->name('notification.delete');
Route::post('/notifications/test', [NotificationController::class, 'testNotification'])->middleware('throttle:test-notifications')->name('notification.test');

// Push preferences
Route::get('/notification-preferences', [NotificationController::class, 'preferences'])->name('notification.preferences');
Route::put('/notification-preferences', [NotificationController::class, 'updatePreferences'])->name('notification.preferences.update');

// Push devices (FCM tokens)
Route::get('/devices', [PushDeviceController::class, 'index'])->name('device.index');
Route::post('/devices', [PushDeviceController::class, 'register'])->middleware('throttle:push-devices')->name('device.register');
Route::post('/devices/unregister', [PushDeviceController::class, 'unregister'])->name('device.unregister');
