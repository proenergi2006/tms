<?php

namespace App\Modules\Monitoring\Telematics;

use App\Modules\Monitoring\Models\TelematicsDevice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Vendor yang sudah mengirim payload kanonik {items:[...]} dengan tanda tangan HMAC-SHA256. */
class CanonicalProvider implements TelematicsProvider
{
    /** @param array<string, mixed> $config */
    public function __construct(protected array $config) {}

    public function verify(string $rawBody, array $headers): bool
    {
        $secret = (string) ($this->config['secret'] ?? '');
        $signature = (string) ($headers['x-signature'] ?? '');
        if ($secret === '' || $signature === '') {
            return false; // fail-closed: tanpa secret terkonfigurasi, semua webhook ditolak
        }

        $timestamp = $headers['x-timestamp'] ?? null;
        if ($timestamp !== null && abs(time() - (int) $timestamp) > (int) config('telematics.replay_window_seconds', 300)) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', ($timestamp !== null ? $timestamp.'.' : '').$rawBody, $secret);

        return hash_equals($expected, $signature);
    }

    public function parseWebhook(array $body): array
    {
        return $body['items'] ?? [];
    }

    public function pull(Carbon $since): array
    {
        $base = $this->config['base_url'] ?? null;
        if (empty($base)) {
            return [];
        }

        try {
            $response = Http::withToken((string) ($this->config['token'] ?? ''))->timeout(30)
                ->get(rtrim($base, '/').'/export', ['since' => $since->toIso8601String()]);

            return $response->successful() ? ($response->json('items') ?? []) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Template URL dari .env, mis. https://vendor.example/live/{device_id}/{channel}.m3u8
     * (TELEMATICS_<VENDOR>_LIVE_URL). Vendor yang butuh token sesaat / signed URL cukup
     * meng-override method ini di adapternya.
     */
    public function liveStreams(TelematicsDevice $device): array
    {
        $template = (string) ($this->config['live_url_template'] ?? '');
        if ($template === '') {
            return [];
        }

        $labels = $this->config['live_channels'] ?? [1 => 'Kamera jalan (depan)', 2 => 'Kamera pengemudi (DMS)'];
        $type = (string) ($this->config['live_type'] ?? 'hls');
        $streams = [];
        foreach ($labels as $channel => $label) {
            $streams[] = [
                'channel' => (int) $channel,
                'label' => (string) $label,
                'url' => strtr($template, ['{device_id}' => rawurlencode($device->device_id), '{channel}' => (string) $channel, '{plate}' => rawurlencode($device->plate)]),
                'type' => $type,
            ];
        }

        return $streams;
    }

    public function videoHistoryUrl(TelematicsDevice $device, int $channel, Carbon $start, Carbon $end): ?string
    {
        return null;
    }

    public function voiceSupported(): bool
    {
        return ! empty($this->config['base_url']) && (bool) ($this->config['voice_enabled'] ?? false);
    }

    /** Kontrak vendor generik: POST {base_url}/devices/{device_id}/voice {text} dengan Bearer token. */
    public function sendVoice(TelematicsDevice $device, string $text): bool
    {
        if (! $this->voiceSupported()) {
            return false;
        }

        try {
            return Http::withToken((string) ($this->config['token'] ?? ''))->timeout(10)
                ->post(rtrim((string) $this->config['base_url'], '/').'/devices/'.rawurlencode($device->device_id).'/voice', ['text' => $text])->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /** Template WebSocket dari .env, mis. wss://vendor/intercom/{device_id} (TELEMATICS_<VENDOR>_INTERCOM_URL). */
    public function intercom(TelematicsDevice $device): ?array
    {
        $template = (string) ($this->config['intercom_url_template'] ?? '');

        return $template === '' ? null : [
            'type' => 'ws', 'format' => (string) ($this->config['intercom_format'] ?? 'webm-opus'),
            'url' => strtr($template, ['{device_id}' => rawurlencode($device->device_id), '{plate}' => rawurlencode($device->plate)]),
        ];
    }
}
