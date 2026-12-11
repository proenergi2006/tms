<?php

// Saklar sementara: modul baru (Monitoring, Penilaian Driver, Shipment, Fleet
// Monitoring, Akun POD, laporan SLA & Fuel Loss, Riwayat Stok, tindak lanjut
// notifikasi) hanya untuk IT. Buka ke role lain: set
// TMS_NEW_MODULES_IT_ONLY=false lalu jalankan RolePermissionSeeder.
return [
    'new_modules_it_only' => (bool) env('TMS_NEW_MODULES_IT_ONLY', true),
];
