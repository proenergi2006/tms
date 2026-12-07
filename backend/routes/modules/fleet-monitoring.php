<?php

// Fleet Monitoring — posisi live driver via integrasi OSPOD (repo terpisah,
// lihat App\Modules\FleetMonitoring). Permission SAMA dengan fleet.view
// (RolePermissionSeeder) karena secara fungsional ini perluasan visibilitas
// armada yang sudah ada, bukan kapabilitas baru yang butuh role terpisah.

use App\Modules\FleetMonitoring\Http\Controllers\FleetMonitoringController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:fleet-monitoring.view')->group(function () {
    Route::get('fleet-monitoring/positions', [FleetMonitoringController::class, 'positions']);
    Route::get('fleet-monitoring/active-risks', [FleetMonitoringController::class, 'activeRisks']);
});
