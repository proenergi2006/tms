<?php

namespace App\Modules\Monitoring\Telematics;

use App\Modules\Monitoring\Models\TelematicsDevice;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Adapter McEasy (docs.mceasy.com): webhook satu-event-per-request → item kanonik.
 *
 * STATUS: kerangka berdasarkan dokumentasi publik. Nama field di dalam `event.data`
 * BELUM diverifikasi dengan contoh JSON asli, maka pengambilan field memakai beberapa
 * kemungkinan nama (lihat pick()). Yang harus dikonfirmasi ke vendor ditandai [KONFIRMASI].
 *
 * - Tanda tangan : header X-McEasyWebhook-Signature = "v<ver>:" + base64(HMAC-SHA256(
 *                  "{timestamp}|>{eventId}|>{body}", secret)). [KONFIRMASI] satuan timestamp,
 *                  apakah secret di-decode base64, dan apakah {body} = body mentah atau event.data.
 *                  Semua varian itu dicoba; kunci tetap rahasia sehingga tidak melemahkan keamanan.
 * - Pemetaan     : event_id numerik McEasy → kode kanonik (EVENTS). Event yang tidak dipakai TMS diabaikan
 *                  (tidak dihitung gagal). Bisa diubah lewat config telematics.vendors.mceasy.event_overrides.
 * - Driver       : ID driver McEasy BUKAN ID SYOP; tidak dipakai untuk atribusi (hanya dicatat di detail).
 *                  Atribusi memakai sesi login unit / plat seperti vendor lain.
 */
class McEasyProvider extends CanonicalProvider
{
    /** event_id McEasy → kode kanonik EventCatalog. null = tidak dipakai TMS. */
    public const EVENTS = [
        4 => 'overspeed', 10 => 'harsh_braking', 11 => 'harsh_acceleration', 12 => 'harsh_cornering',
        18 => 'dms_fatigue_l1', 19 => 'dms_fatigue_l2', 20 => 'dms_yawn', 21 => 'dms_distraction',
        22 => 'dms_smoking', 23 => 'dms_phone', 25 => 'dms_seatbelt', 14 => 'sos',
        // Perlu keputusan: Missing Face = wajah tak terdeteksi (kamera tertutup ATAU driver tak di kursi).
        // Default konservatif: hanya skor, tanpa alert kritis.
        24 => 'dms_distraction',
        9 => 'camera_blocked', // Tamper
    ];

    /** Event yang membawa posisi/BBM/status, bukan alert. */
    private const POSITION = [1, 17, 13]; // Location, Location+FleetTask, Engine (ON/OFF)

    private const FUEL = [3];

    private const STATUS = [51]; // Vehicle Status (heartbeat + posisi + BBM bila ada)

    public function verify(string $rawBody, array $headers): bool
    {
        $secret = (string) ($this->config['secret'] ?? '');
        $signature = (string) ($headers['x-mceasywebhook-signature'] ?? '');
        $timestamp = (string) ($headers['x-mceasywebhook-timestamp'] ?? '');
        $eventId = (string) ($headers['x-mceasywebhook-event'] ?? '');
        if ($secret === '' || $signature === '' || $timestamp === '' || ! ctype_digit($timestamp)) {
            return false; // fail-closed
        }

        // Timestamp UNIX milidetik (dokumen); toleransi bila detik.
        $seconds = (float) $timestamp > 1e11 ? (float) $timestamp / 1000 : (float) $timestamp;
        if (abs(time() - $seconds) > (int) config('telematics.replay_window_seconds', 300)) {
            return false;
        }

        $given = preg_replace('/^v\d+(\.\d+)?:/', '', $signature);

        $keys = [$secret];
        $decoded = base64_decode($secret, true);
        if ($decoded !== false && $decoded !== '') {
            array_unshift($keys, $decoded);
        }

        $bodies = [$rawBody];
        $json = json_decode($rawBody, true);
        if (is_array($json) && isset($json['event']['data'])) {
            $bodies[] = json_encode($json['event']['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        foreach ($keys as $key) {
            foreach ($bodies as $body) {
                $expected = base64_encode(hash_hmac('sha256', "{$timestamp}|>{$eventId}|>{$body}", $key, true));
                if (hash_equals($expected, $given)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string, mixed> $body */
    public function parseWebhook(array $body): array
    {
        $eventId = (int) ($body['event_id'] ?? 0);
        $data = $body['event']['data'] ?? [];
        if ($eventId === 0 || ! is_array($data)) {
            return [];
        }

        $plate = $this->str($this->pick($data, ['vehicle.license_plate', 'vehicle.licensePlate', 'vehicle.plate_number', 'vehicle.plate', 'license_plate', 'licensePlate', 'plate_number', 'plate']));
        $imei = $this->str($this->pick($data, ['vehicle.imei', 'device.imei', 'imei']));
        $time = $this->time($this->pick($data, ['time', 'timestamp', 'event_time', 'occurred_at', 'recorded_at', 'datetime']) ?? ($body['event_time'] ?? null));
        $lat = $this->num($this->pick($data, ['latitude', 'lat', 'location.latitude', 'location.lat', 'position.latitude', 'position.lat', 'coordinate.latitude']));
        $lng = $this->num($this->pick($data, ['longitude', 'lng', 'lon', 'location.longitude', 'location.lng', 'location.lon', 'position.longitude', 'position.lng', 'coordinate.longitude']));
        $speed = $this->num($this->pick($data, ['speed', 'speed_kmh', 'movement.speed', 'location.speed', 'gps.speed']));
        $id = 'mc-'.$eventId.'-'.substr(sha1(json_encode($body)), 0, 20); // dedupe: retry vendor = isi sama = id sama
        $base = array_filter(['plate' => $plate, 'device_id' => $imei, 'time' => $time], fn ($v) => $v !== null);

        if (in_array($eventId, self::STATUS, true)) {
            return $this->status($id, $base, $data, $lat, $lng, $speed);
        }
        if (in_array($eventId, self::POSITION, true)) {
            return $lat !== null && $lng !== null ? [$this->position($id, $base, $data, $lat, $lng, $speed)] : [];
        }
        if (in_array($eventId, self::FUEL, true)) {
            $fuel = $this->fuel($id, $base, $data);

            return $fuel ? [$fuel] : [];
        }

        $code = $this->codeFor($eventId);
        if ($code === null || $plate === null) {
            return []; // tidak dipakai TMS (atau tanpa plat → tak bisa dihubungkan ke unit)
        }

        $link = $this->pick($data, ['link', 'video_url', 'media.url', 'media_url']);
        $driver = $this->pick($data, ['driver.id', 'driver_id']);

        return [$base + array_filter([
            'kind' => 'event', 'id' => $id, 'code' => $code, 'lat' => $lat, 'lng' => $lng, 'speed' => $speed,
            'video_url' => is_string($link) && str_starts_with($link, 'http') ? $link : null,
            'detail' => array_filter(['mceasy_event_id' => $eventId, 'mceasy_event' => $body['event_name'] ?? null, 'mceasy_driver_id' => $driver, 'link' => is_string($link) ? $link : null]),
        ], fn ($v) => $v !== null)];
    }

    /** Pull REST belum diimplementasi: skema respons McEasy belum terverifikasi (dirender dinamis di portal). */
    public function pull(Carbon $since): array
    {
        return [];
    }

    /** McEasy hanya menyediakan VoIP/webview; tidak ada TTS maupun gateway WebSocket. */
    public function voiceSupported(): bool
    {
        return false;
    }

    public function sendVoice(TelematicsDevice $device, string $text): bool
    {
        return false;
    }

    public function intercom(TelematicsDevice $device): ?array
    {
        return null;
    }

    private function codeFor(int $eventId): ?string
    {
        $override = $this->config['event_overrides'][$eventId] ?? null;
        if ($override !== null) {
            return $override === '' ? null : (string) $override;
        }
        if ($eventId === 8) { // Door: hanya relevan bila sensor pintu dipasang di man hole
            return ! empty($this->config['door_as_manhole']) ? 'manhole_open' : null;
        }

        return self::EVENTS[$eventId] ?? null;
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $data @return array<int, array<string, mixed>> */
    private function status(string $id, array $base, array $data, ?float $lat, ?float $lng, ?float $speed): array
    {
        $items = [$base + ['kind' => 'health', 'id' => $id.'-h', 'camera_status' => 'ok']]; // heartbeat; status kamera [KONFIRMASI]
        if ($lat !== null && $lng !== null) {
            $items[] = $this->position($id.'-p', $base, $data, $lat, $lng, $speed);
        }
        if ($fuel = $this->fuel($id.'-f', $base, $data)) {
            $items[] = $fuel;
        }

        return $items;
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $data @return array<string, mixed> */
    private function position(string $id, array $base, array $data, float $lat, float $lng, ?float $speed): array
    {
        $ign = $this->pick($data, ['engine_on', 'ignition', 'engine', 'engine_status', 'movement.engine_on']);
        $heading = $this->num($this->pick($data, ['heading', 'direction', 'course', 'bearing', 'location.heading']));

        return $base + array_filter([
            'kind' => 'position', 'id' => $id, 'lat' => $lat, 'lng' => $lng, 'speed' => $speed,
            'heading' => $heading !== null ? (int) $heading : null,
            'ignition' => is_bool($ign) ? $ign : (is_numeric($ign) ? (bool) $ign : (is_string($ign) ? in_array(strtolower($ign), ['on', 'true', '1'], true) : null)),
        ], fn ($v) => $v !== null);
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $data @return array<string, mixed>|null */
    private function fuel(string $id, array $base, array $data): ?array
    {
        $liters = $this->num($this->pick($data, ['fuel.liter', 'fuel.liters', 'fuel.volume', 'fuel_liter', 'fuel_liters', 'liter', 'liters', 'fuel.level_liter']));
        if ($liters === null) {
            return null; // persen saja tidak cukup: butuh kapasitas tangki
        }

        return $base + array_filter([
            'kind' => 'fuel', 'id' => $id, 'level_liters' => $liters,
            'odometer_km' => $this->num($this->pick($data, ['odometer', 'odometer_km', 'mileage'])),
        ], fn ($v) => $v !== null);
    }

    /** Ambil nilai dari beberapa kemungkinan jalur (notasi titik); jalur pertama yang ada menang. */
    private function pick(array $data, array $paths): mixed
    {
        foreach ($paths as $path) {
            $cur = $data;
            foreach (explode('.', $path) as $seg) {
                if (! is_array($cur) || ! array_key_exists($seg, $cur)) {
                    continue 2;
                }
                $cur = $cur[$seg];
            }
            if ($cur !== null && $cur !== '') {
                return $cur;
            }
        }

        return null;
    }

    private function str(mixed $v): ?string
    {
        return is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
    }

    private function num(mixed $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }

    /** Waktu → ISO 8601. Angka: milidetik bila > 1e11, selain itu detik. [KONFIRMASI] zona string tanpa offset (dianggap UTC). */
    private function time(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            if (is_numeric($v)) {
                $n = (float) $v;

                return Carbon::createFromTimestamp($n > 1e11 ? $n / 1000 : $n)->toIso8601String();
            }

            return Carbon::parse((string) $v, 'UTC')->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }
}
