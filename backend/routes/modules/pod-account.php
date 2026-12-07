<?php

// Akun login OSPOD (pod_drivers) — provisioning/reset PIN/unlock via
// integrasi OSPOD (repo terpisah, lihat App\Modules\PodAccount). TERPISAH
// dari master-data.view/manage (itu untuk data master Driver TMS sendiri:
// lisensi/cabang/armada) — ini kredensial LOGIN aplikasi driver (No. Telepon
// + PIN). pod-account.view dibagi luas (dispatcher perlu tahu siapa yang
// bisa login), pod-account.manage lebih sempit (lihat RolePermissionSeeder).

use App\Modules\PodAccount\Http\Controllers\PodAccountController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:pod-account.view')->group(function () {
    Route::get('pod-accounts', [PodAccountController::class, 'index']);
    Route::get('pod-accounts/behavior-summary', [PodAccountController::class, 'fleetBehaviorSummary']);
    Route::get('pod-accounts/{id}/behavior-summary', [PodAccountController::class, 'behaviorSummary']);
});

Route::middleware('permission:pod-account.manage')->group(function () {
    Route::post('pod-accounts', [PodAccountController::class, 'store']);
    Route::patch('pod-accounts/{id}', [PodAccountController::class, 'update']);
    Route::post('pod-accounts/{id}/reset-pin', [PodAccountController::class, 'resetPin']);
    Route::post('pod-accounts/{id}/unlock', [PodAccountController::class, 'unlock']);
});
