<?php

// Dashboard Logistik Cabang (Monitoring Center, Driver Safety, Fleet, Customer
// Experience) + alert, geofence, komplain, coaching, pengaturan, perangkat.
// Webhook perangkat ada di luar grup auth (lihat routes/api.php).

use App\Modules\Monitoring\Http\Controllers\CoachingController;
use App\Modules\Monitoring\Http\Controllers\ComplaintController;
use App\Modules\Monitoring\Http\Controllers\MonitoringController;
use App\Modules\Monitoring\Http\Controllers\MonitoringSettingsController;
use App\Modules\Monitoring\Http\Controllers\RouteController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:dashboard.view')->group(function () {
    Route::get('dashboards/{pillar}', [MonitoringController::class, 'dashboard']);
    Route::get('alerts', [MonitoringController::class, 'alertIndex']);
    Route::get('alerts/{id}/video', [MonitoringController::class, 'alertVideo'])->whereNumber('id');
    Route::get('monitoring/geofences', [MonitoringSettingsController::class, 'geofences']);
    Route::get('monitoring/settings', [MonitoringSettingsController::class, 'settings']);
    Route::get('monitoring/routes', [RouteController::class, 'index']);
    Route::get('monitoring/devices', [MonitoringSettingsController::class, 'devices']);
    Route::get('monitoring/live-map', [MonitoringController::class, 'liveMap']);
    Route::get('monitoring/trail-units', [MonitoringController::class, 'trailUnits']);
    Route::get('monitoring/trail', [MonitoringController::class, 'trail']);
    Route::get('monitoring/mceasy/overview', [MonitoringController::class, 'mceasyOverview']);
    Route::get('monitoring/mceasy/summary', [MonitoringController::class, 'mceasySummary']);
    Route::get('monitoring/mceasy/fuel', [MonitoringController::class, 'mceasyFuel']);
    Route::get('monitoring/mceasy/geofences', [MonitoringController::class, 'mceasyGeofences']);
    Route::get('monitoring/daily-summary', [MonitoringController::class, 'dailySummary']);
    Route::get('monitoring/mceasy/notifications', [MonitoringController::class, 'mceasyNotifications']);
    Route::get('monitoring/reports', [MonitoringController::class, 'reportCatalog']);
    Route::get('monitoring/reports/{key}', [MonitoringController::class, 'reportRun'])->where('key', '[a-z0-9-]+');
    Route::get('complaints', [ComplaintController::class, 'index']);
    Route::get('coachings', [CoachingController::class, 'index']);
});

Route::middleware('permission:camera.live')->get('monitoring/live-stream', [MonitoringController::class, 'liveStream']);
Route::middleware('permission:camera.live')->get('monitoring/cameras', [MonitoringController::class, 'cameras']);
Route::middleware('permission:camera.live')->get('monitoring/video-history', [MonitoringController::class, 'videoHistory']);
Route::middleware('permission:camera.live')->get('monitoring/media', [MonitoringController::class, 'mediaIndex']);
Route::middleware('permission:camera.live')->get('monitoring/media/{id}', [MonitoringController::class, 'mediaShow'])->whereNumber('id');
Route::middleware('permission:camera.live')->get('monitoring/media/{id}/address', [MonitoringController::class, 'mediaAddress'])->whereNumber('id');

Route::middleware('permission:intercom.talk')->prefix('monitoring/intercom')->group(function () {
    Route::get('/', [MonitoringController::class, 'intercomInfo']);
    Route::post('voice', [MonitoringController::class, 'intercomVoice']);
    Route::post('talk-log', [MonitoringController::class, 'intercomTalkLog']);
});

Route::middleware('permission:alert.handle')->group(function () {
    Route::post('alerts/{id}/acknowledge', [MonitoringController::class, 'acknowledge'])->whereNumber('id');
    Route::post('alerts/{id}/handle', [MonitoringController::class, 'handle'])->whereNumber('id');
    Route::post('alerts/bulk-close', [MonitoringController::class, 'bulkClose']);
    Route::post('alerts/{id}/close', [MonitoringController::class, 'close'])->whereNumber('id');
});

Route::middleware('permission:monitoring.manage')->prefix('monitoring')->group(function () {
    Route::put('settings', [MonitoringSettingsController::class, 'updateSettings']);
    Route::get('share-links', [\App\Modules\Monitoring\Http\Controllers\ShareLinkController::class, 'index']);
    Route::post('share-links', [\App\Modules\Monitoring\Http\Controllers\ShareLinkController::class, 'store']);
    Route::delete('share-links/{id}', [\App\Modules\Monitoring\Http\Controllers\ShareLinkController::class, 'destroy'])->whereNumber('id');
    Route::get('share-links/{id}/logs', [\App\Modules\Monitoring\Http\Controllers\ShareLinkController::class, 'logs'])->whereNumber('id');
    Route::post('notify-test', [MonitoringSettingsController::class, 'notifyTest']);
    Route::get('routes/suggestions', [RouteController::class, 'suggestions']);
    Route::post('routes', [RouteController::class, 'store']);
    Route::put('routes/{id}', [RouteController::class, 'update'])->whereNumber('id');
    Route::delete('routes/{id}', [RouteController::class, 'destroy'])->whereNumber('id');
    Route::post('geofences', [MonitoringSettingsController::class, 'storeGeofence']);
    Route::put('geofences/{id}', [MonitoringSettingsController::class, 'updateGeofence'])->whereNumber('id');
    Route::delete('geofences/{id}', [MonitoringSettingsController::class, 'destroyGeofence'])->whereNumber('id');
    Route::get('shifts', [MonitoringSettingsController::class, 'shifts']);
    Route::post('shifts', [MonitoringSettingsController::class, 'storeShift']);
    Route::delete('shifts/{id}', [MonitoringSettingsController::class, 'destroyShift'])->whereNumber('id');
    Route::post('shift-assignments', [MonitoringSettingsController::class, 'assign']);
    Route::delete('shift-assignments/{id}', [MonitoringSettingsController::class, 'unassign'])->whereNumber('id');
    Route::get('customers', [MonitoringSettingsController::class, 'customers']);
    Route::put('customers', [MonitoringSettingsController::class, 'saveCustomer']);
});

Route::middleware('permission:complaint.manage')->group(function () {
    Route::post('complaints', [ComplaintController::class, 'store']);
    Route::post('complaints/{id}/close', [ComplaintController::class, 'close'])->whereNumber('id');
});

Route::middleware('permission:driver-score.review')->group(function () {
    Route::post('coachings', [CoachingController::class, 'store']);
    Route::post('coachings/{id}/complete', [CoachingController::class, 'complete'])->whereNumber('id');
});
