<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Key/AAD SSO dari tim SYOP (lihat App\Http\Controllers\SsoController).
    'syop_sso' => [
        'key' => env('SYOP_SSO_KEY'),
        'aad' => env('SYOP_SSO_AAD', 'syop-v3-to-v4'),
    ],

    // Integrasi OSPOD (repo terpisah, mobile driver POD) — Fleet Monitoring,
    // lihat App\Modules\FleetMonitoring\Services\FleetMonitoringService.
    // API key server-to-server, BUKAN token pengguna — didapat dari sisi
    // OSPOD (App\Http\Middleware\TmsApiKey, config('services.tms.api_key')
    // di repo itu).
    // Google Map Tiles API untuk peta monitoring.
    // Nama jalan dari koordinat (Media Kendaraan): 'off' untuk mematikan.
    'geocoder' => env('TMS_GEOCODER', 'on'),

    'google_maps' => [
        'key' => env('GOOGLE_MAPS_API_KEY'),
    ],

    'ospod' => [
        'base_url' => env('OSPOD_API_BASE_URL'),
        'tms_api_key' => env('OSPOD_TMS_API_KEY'),
        // Zona waktu jam trip dari OSPOD bila dikirim tanpa offset.
        'timezone' => env('OSPOD_TIMEZONE', 'Asia/Jakarta'),
    ],

    // Endpoint GET /api/v1/ospod/fleet-legal-docs (App\Http\Middleware\OspodApiKey)
    // — arah KEBALIKAN dari 'ospod' di atas: di sini OSPOD yang memanggil TMS
    // (untuk menampilkan masa berlaku dokumen legal kendaraan ke driver).
    // Isi dengan string acak panjang (mis.
    // `php artisan tinker --execute="echo bin2hex(random_bytes(32));"`) saat
    // deploy dan berikan ke tim OSPOD sebagai TMS_OSPOD_CONSUMER_API_KEY
    // mereka. Kosong = endpoint menolak SEMUA request (fail-closed).
    'ospod_consumer' => [
        'api_key' => env('OSPOD_CONSUMER_API_KEY'),
        // Opsional — dipakai untuk rotasi key tanpa downtime, lihat
        // App\Http\Middleware\OspodApiKey.
        'previous_api_key' => env('OSPOD_CONSUMER_API_KEY_PREVIOUS'),
        // Opsional — daftar IP server OSPOD dipisah koma, lapisan tambahan
        // di luar API key. Kosong = tidak ada pembatasan jaringan.
        'allowed_ips' => env('OSPOD_CONSUMER_ALLOWED_IPS'),
    ],

];
