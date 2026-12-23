<?php

// Saklar sementara: modul baru (Monitoring, Penilaian Driver, Shipment, Fleet
// Monitoring, Akun POD, laporan SLA & Fuel Loss, Riwayat Stok, tindak lanjut
// notifikasi) hanya untuk IT. Buka ke role lain: set
// TMS_NEW_MODULES_IT_ONLY=false lalu jalankan RolePermissionSeeder.
return [
    'new_modules_it_only' => (bool) env('TMS_NEW_MODULES_IT_ONLY', true),

    // Percontohan menu Pengiriman selagi modul baru dibatasi ke IT: daftar "role@KODE_CABANG" dipisah koma.
    // Hanya izin shipment.view yang dibuka, dan data tetap dibatasi ke cabang user (ShipmentService).
    // Kosongkan (TMS_PILOT_SHIPMENT=) untuk menutup lagi.
    'pilot_shipment' => array_values(array_filter(array_map('trim', explode(',', (string) env('TMS_PILOT_SHIPMENT', 'fleet_operations@SMD'))))),
];
