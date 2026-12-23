<?php

use App\Modules\Monitoring\Telematics\CanonicalProvider;
use App\Modules\Monitoring\Telematics\ExampleVendorProvider;
use App\Modules\Monitoring\Telematics\McEasyProvider;

// Integrasi perangkat telematika (MDVR/GPS/ADAS/DMS/CANbus) — vendor-agnostik.
// Vendor baru = tambahkan satu entri di sini (+ adapter bila format datanya
// bukan payload kanonik, lihat docs/telematics-integration.md). Rahasia
// (secret/token) HANYA dari env, tidak pernah disimpan di database.
return [
    'vendors' => [
        // Vendor "generic": mengirim payload kanonik apa adanya (atau lewat n8n/middleware
        // yang menerjemahkan ke payload kanonik). Dipakai juga oleh simulator.
        'generic' => [
            'adapter' => CanonicalProvider::class,
            'secret' => env('TELEMATICS_GENERIC_SECRET'),
            'base_url' => env('TELEMATICS_GENERIC_BASE_URL'),
            'token' => env('TELEMATICS_GENERIC_TOKEN'),
            // Siaran langsung kamera: template URL, mis. https://host/live/{device_id}/{channel}.m3u8
            'live_url_template' => env('TELEMATICS_GENERIC_LIVE_URL'),
            'live_type' => env('TELEMATICS_GENERIC_LIVE_TYPE', 'hls'),
            // Intercom ke speaker kabin: pesan suara (TTS) + bicara langsung lewat gateway WebSocket
            'voice_enabled' => (bool) env('TELEMATICS_GENERIC_VOICE', false),
            'intercom_url_template' => env('TELEMATICS_GENERIC_INTERCOM_URL'),
            'intercom_format' => env('TELEMATICS_GENERIC_INTERCOM_FORMAT', 'webm-opus'),
        ],
        // McEasy (docs.mceasy.com). Webhook: POST /api/v1/telematics/webhook/mceasy. Secret diterbitkan support McEasy
        // (isi persis seperti yang diberikan). Live view = webview iframe; isi LIVE_URL mis.
        // https://DOMAIN/webview/livestream?imei={device_id}&channel={channel}&token=... dengan LIVE_TYPE=iframe.
        'mceasy' => [
            'adapter' => McEasyProvider::class,
            'secret' => env('TELEMATICS_MCEASY_SECRET'),
            'base_url' => env('TELEMATICS_MCEASY_BASE_URL') ?: 'https://vsms-v2-public.mceasy.com/v1',
            'token' => env('TELEMATICS_MCEASY_TOKEN'),
            // Plat yang ditarik, dipisah koma. Kosong = seluruh armada TMS.
            'plates' => env('TELEMATICS_MCEASY_PLATES'),
            // Standar konsumsi (km/L) dan harga BBM (Rp/L) untuk rangkuman — BBM = jarak ÷ standar, sama seperti dashboard McEasy.
            'fuel_kml' => (float) (env('TELEMATICS_MCEASY_FUEL_KML') ?: 3),
            // Satuan field fuelFiltered di /vehicles/statuses: 'percent' (bawaan, dikonversi pakai fuelCapacity) atau 'liter'.
            // Terbukti dari tampilan McEasy: 44,32 dari kapasitas 315 L = 139,608 L.
            'fuel_unit' => env('TELEMATICS_MCEASY_FUEL_UNIT', 'percent'),
            'fuel_price' => (float) (env('TELEMATICS_MCEASY_FUEL_PRICE') ?: 6800),
            // IMEI kamera per unit untuk live view: "PLAT=IMEI", dipisah koma.
            'cameras' => env('TELEMATICS_MCEASY_CAMERAS'),
            'live_url_template' => env('TELEMATICS_MCEASY_LIVE_URL'),
            'live_type' => env('TELEMATICS_MCEASY_LIVE_TYPE', 'iframe'),
            // Opsional; kosong = diturunkan dari live_url_template (/webview/livestream → /webview/video-history).
            // Halaman web McEasy (butuh login) untuk tombol "Buka di McEasy".
            'web_history_url' => env('TELEMATICS_MCEASY_WEB_HISTORY_URL', 'https://pro-energi.mceasy.com/video-history/'),
            // Opsional; kosong = diturunkan dari live_url_template (/webview/livestream → /webview/voip).
            'voip_url_template' => env('TELEMATICS_MCEASY_VOIP_URL'),
            'history_url_template' => env('TELEMATICS_MCEASY_HISTORY_URL'),
            // Halaman "Vehicle Media" di aplikasi web McEasy (perlu login McEasy) untuk tombol "Buka di McEasy".
            'web_media_url' => env('TELEMATICS_MCEASY_WEB_MEDIA_URL') ?: 'https://pro-energi.mceasy.com/vehicle-media/',
            // Door (DVC-A1/D1) dianggap man hole HANYA bila sensor pintu terpasang di man hole.
            'door_as_manhole' => (bool) env('TELEMATICS_MCEASY_DOOR_AS_MANHOLE', false),
            // Ubah pemetaan event_id McEasy → kode kanonik; '' = abaikan event itu. Mis. [24 => 'camera_blocked', 26 => '']
            'event_overrides' => [],
        ],
        // Contoh vendor dengan format sendiri — ganti sesuai dokumentasi vendor terpilih.
        'example' => [
            'adapter' => ExampleVendorProvider::class,
            'secret' => env('TELEMATICS_EXAMPLE_SECRET'),
            'base_url' => env('TELEMATICS_EXAMPLE_BASE_URL'),
            'token' => env('TELEMATICS_EXAMPLE_TOKEN'),
            'live_url_template' => env('TELEMATICS_EXAMPLE_LIVE_URL'),
            'live_type' => env('TELEMATICS_EXAMPLE_LIVE_TYPE', 'hls'),
            'voice_enabled' => (bool) env('TELEMATICS_EXAMPLE_VOICE', false),
            'intercom_url_template' => env('TELEMATICS_EXAMPLE_INTERCOM_URL'),
            'intercom_format' => env('TELEMATICS_EXAMPLE_INTERCOM_FORMAT', 'webm-opus'),
        ],
    ],

    // Driver tetap per unit ("PLAT=syop_driver_id", dipisah koma), dipakai hanya bila perangkat,
    // sesi login, dan SPJ aktif tidak menunjukkan siapa pengemudinya.
    'default_drivers' => env('TELEMATICS_DEFAULT_DRIVERS'),

    // true = peta monitoring memakai lokasi HP driver (PWA) untuk unit yang tidak punya data GPS.
    // Sumber odometer untuk jadwal servis: 'manual' (isian di log BBM; telematika hanya dipakai bila belum ada isian manual)
    // atau 'telemetry' (odometer harian McEasy). Ganti ke 'telemetry' setelah nilainya dicocokkan dengan dasbor truk.
    'odometer_source' => env('TMS_ODOMETER_SOURCE', 'manual'),

    'map_phone_location' => (bool) env('TMS_MAP_PHONE_LOCATION', false),

    // Stream contoh publik, HANYA dipakai saat mode simulasi menyala dan vendor belum terhubung.
    'demo_stream_url' => env('TELEMATICS_DEMO_STREAM_URL', 'https://test-streams.mux.dev/x36xhzz/x36xhzz.m3u8'),

    // Toleransi selisih jam (detik) antara X-Timestamp webhook dan jam server (cegah replay).
    'replay_window_seconds' => 300,
];
