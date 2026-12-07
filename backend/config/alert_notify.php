<?php

// Notifikasi alert Monitoring Center ke Telegram & WhatsApp. Kredensial HANYA dari env; penerima (chat id / nomor)
// dan ambang severity diatur di layar Pengaturan → Notifikasi.
return [
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
    ],
    // Gateway WhatsApp generik: POST form {target, message} dengan header Authorization: <token> (format umum
    // gateway WA berbayar di Indonesia, mis. Fonnte). Vendor lain cukup mengganti WhatsAppChannel.
    'whatsapp' => [
        'url' => env('WHATSAPP_GATEWAY_URL'),
        'token' => env('WHATSAPP_GATEWAY_TOKEN'),
        'target_field' => env('WHATSAPP_GATEWAY_TARGET_FIELD', 'target'),
        'message_field' => env('WHATSAPP_GATEWAY_MESSAGE_FIELD', 'message'),
    ],
    // Tautan di pesan agar penerima langsung membuka dashboard.
    'dashboard_url' => env('ALERT_DASHBOARD_URL', env('APP_URL').'/dashboards'),
];
