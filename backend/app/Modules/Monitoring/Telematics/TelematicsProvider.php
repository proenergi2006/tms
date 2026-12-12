<?php

namespace App\Modules\Monitoring\Telematics;

use App\Modules\Monitoring\Models\TelematicsDevice;
use Illuminate\Support\Carbon;

/**
 * Kontrak adapter vendor. Semua yang keluar dari adapter adalah ITEM KANONIK
 * (lihat docs/telematics-integration.md) — logika penilaian, alert, dan
 * dashboard TIDAK tahu vendor mana yang dipakai. Mengganti vendor = mengganti
 * adapter ini saja.
 */
interface TelematicsProvider
{
    /** Verifikasi keaslian webhook (HMAC/token). @param array<string, string> $headers huruf kecil */
    public function verify(string $rawBody, array $headers): bool;

    /**
     * Terjemahkan body webhook vendor menjadi item kanonik.
     *
     * @param  array<string, mixed>  $body
     * @return array<int, array<string, mixed>>
     */
    public function parseWebhook(array $body): array;

    /**
     * Tarik data terbaru lewat REST API vendor (posisi, BBM, ringkasan trip, status perangkat).
     *
     * @return array<int, array<string, mixed>>
     */
    public function pull(Carbon $since): array;

    /**
     * Alamat siaran langsung kamera unit (MDVR/DMS). Tiap item:
     * {channel:int, label:string, url:string, type:'hls'|'mp4'|'iframe'}. Kosong = belum terhubung.
     *
     * @return array<int, array{channel: int, label: string, url: string, type: string}>
     */
    public function liveStreams(TelematicsDevice $device): array;

    /**
     * Alamat tampilan riwayat video (rekaman di kartu SD unit) untuk satu channel dan rentang waktu
     * (waktu setempat), atau null bila vendor tidak mendukung.
     */
    public function videoHistoryUrl(TelematicsDevice $device, int $channel, Carbon $start, Carbon $end): ?string;

    /** Apakah vendor punya endpoint pesan suara (TTS) ke speaker unit. */
    public function voiceSupported(): bool;

    /** Bacakan teks di speaker kabin unit. true = vendor menerima perintah. */
    public function sendVoice(TelematicsDevice $device, string $text): bool;

    /**
     * Gateway audio dua arah (bicara langsung): {type:'ws', url, format:'webm-opus'|'pcm16-8k'} atau null bila belum terhubung.
     * Browser mengirim audio mikrofon ke url tersebut (WebSocket biner).
     *
     * @return array{type: string, url: string, format: string}|null
     */
    public function intercom(TelematicsDevice $device): ?array;
}
