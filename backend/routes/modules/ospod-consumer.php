<?php

// Endpoint dikonsumsi OSPOD (repo terpisah) — server-to-server via
// App\Http\Middleware\OspodApiKey, TIDAK memakai Sanctum/permission (lihat
// routes/api.php untuk bagaimana grup ini dipasang di luar grup auth:sanctum).

use App\Modules\DriverScoring\Http\Controllers\DriverSelfController;
use App\Modules\Fleet\Http\Controllers\OspodConsumerController;
use Illuminate\Support\Facades\Route;

Route::get('fleet-legal-docs', [OspodConsumerController::class, 'legalDocs']);
Route::get('driver-license-status', [OspodConsumerController::class, 'driverLicenseStatus']);
Route::get('driver-score', [DriverSelfController::class, 'show']);
Route::post('driver-score/appeals', [DriverSelfController::class, 'appeal']);
