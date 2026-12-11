<?php

// Pengiriman — daftar & detail shipment (termasuk foto bukti/tanda tangan)
// via integrasi OSPOD (repo terpisah, lihat App\Modules\Shipment). Permission
// terpisah dari fleet-monitoring.view (data yang ditampilkan beda — riwayat
// & bukti pengiriman, bukan posisi live) walau role yang diberi akses sama
// persis untuk sekarang (lihat RolePermissionSeeder).

use App\Modules\Shipment\Http\Controllers\FuelLossReportController;
use App\Modules\Shipment\Http\Controllers\ShipmentController;
use App\Modules\Shipment\Http\Controllers\SlaReportController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:shipment.view')->group(function () {
    // 'export' HARUS didaftarkan sebelum 'shipments/{id}' — kalau tidak,
    // wildcard {id} akan menangkap literal "export" duluan (lalu gagal di
    // controller karena bukan angka), bukan pernah mencapai method export().
    Route::get('shipments/export', [ShipmentController::class, 'export']);
    Route::get('shipments', [ShipmentController::class, 'index']);
    Route::get('shipments/{id}', [ShipmentController::class, 'show']);
    Route::get('shipments/{id}/audit-log', [ShipmentController::class, 'auditLog']);
    Route::get('shipments/{id}/media', [ShipmentController::class, 'media']);
});

// permission:logistics-report.view (BUKAN shipment.view) — role-nya sama dengan report.view,
// dipisah supaya bisa dibatasi sendiri. Konsisten dengan laporan
// lain (lihat routes/modules/fleet.php, reports/fleet-profitability), ini
// laporan agregat/manajerial, beda kelas akses dari daftar shipment mentah.
Route::middleware('permission:logistics-report.view')->group(function () {
    Route::get('reports/fuel-losses', [FuelLossReportController::class, 'index']);
    Route::get('reports/fuel-losses/export', [FuelLossReportController::class, 'export']);
    Route::get('reports/sla', [SlaReportController::class, 'index']);
    Route::get('reports/sla/export', [SlaReportController::class, 'export']);
});
