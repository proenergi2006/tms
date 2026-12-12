<?php

// Penilaian Driver (BRD Penilaian Driver v1.0) — skor per trip & per driver
// dari data POD PWA (via OSPOD) + nanti perangkat vendor. Tiga tingkat akses
// mengikuti matriks hak akses BRD bab 9: lihat, review event (Tim Fleet),
// konfigurasi/finalisasi (Logistik Manager).

use App\Modules\DriverScoring\Http\Controllers\DriverScoringController;
use App\Modules\DriverScoring\Http\Controllers\DriverSelfController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:driver-score.view')->prefix('driver-scoring')->group(function () {
    Route::get('ranking', [DriverScoringController::class, 'ranking']);
    Route::get('drivers/{syopDriverId}', [DriverScoringController::class, 'driver'])->whereNumber('syopDriverId');
    Route::get('events', [DriverScoringController::class, 'events']);
    Route::get('config', [DriverScoringController::class, 'config']);
    Route::get('appeals', [DriverSelfController::class, 'index']);
});

Route::middleware('permission:driver-score.review')->prefix('driver-scoring')->group(function () {
    Route::patch('events/{id}/review', [DriverScoringController::class, 'review'])->whereNumber('id');
    Route::post('events/bulk-review', [DriverScoringController::class, 'bulkReview']);
    Route::post('appeals/{id}/decide', [DriverSelfController::class, 'decide'])->whereNumber('id');
});

Route::middleware('permission:driver-score.configure')->prefix('driver-scoring')->group(function () {
    Route::put('config', [DriverScoringController::class, 'updateConfig']);
    Route::post('sync', [DriverScoringController::class, 'sync']);
    Route::post('periods/{period}/finalize', [DriverScoringController::class, 'finalize']);
});
