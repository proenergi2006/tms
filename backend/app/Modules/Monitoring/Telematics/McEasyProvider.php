<?php

namespace App\Modules\Monitoring\Telematics;

use App\Modules\Fleet\Models\Fleet;
use App\Modules\Monitoring\Models\TelematicsDevice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    /**
     * alertCode REST (GET /notifications/alert-codes) → kode kanonik. BEDA penomoran dengan event_id webhook.
     * Kode yang tidak ada di sini diabaikan. 15 (idle) sengaja tidak dipakai: idle dihitung
     * TMS dari posisi + status mesin (VehicleStateService), supaya tidak tercatat dua kali.
     */
    public const ALERT_CODES = [
        8 => 'overspeed', 11 => 'sos',
        23 => 'harsh_braking', 24 => 'harsh_acceleration', 25 => 'harsh_cornering',
        50 => 'dms_fatigue_l1', 51 => 'dms_fatigue_l2', 52 => 'dms_distraction', 53 => 'dms_yawn',
        54 => 'dms_smoking', 55 => 'dms_phone', 56 => 'dms_distraction', 110 => 'dms_seatbelt',
        111 => 'camera_blocked', 112 => 'camera_blocked',
        90 => 'adas_forward_collision', 91 => 'adas_headway', 92 => 'adas_lane_departure',
        // Alert perangkat & keselamatan (usulan pemetaan POC minggu 3).
        // Kode 1 (Device disarmed) SENGAJA tidak dipetakan: di data unit uji muncul berulang setiap mesin hidup/mati, jadi jadi noise.
        153 => 'gps_removal_high', 154 => 'gps_removal_suspect', 2 => 'device_low_power',
        134 => 'adas_human_detection', 18 => 'engine_overheat', 49 => 'shock', 104 => 'geofence_long_stop',
    ];

    /** Tarik posisi terkini dan GET /notifications. Item yang sudah pernah masuk dibuang oleh dedupe di TelematicsIngestService. */
    public function pull(Carbon $since): array
    {
        $base = rtrim((string) ($this->config['base_url'] ?? ''), '/');
        $token = (string) ($this->config['token'] ?? '');
        if ($base === '' || $token === '') {
            return [];
        }

        // McEasy meminta waktu dalam UTC+07 dan membatasi rentang 168 jam per permintaan, jadi
        // rentang panjang dipecah. Dimundurkan 8 jam supaya data yang terlambat terkirim tetap tertangkap.
        $end = now()->setTimezone('Asia/Jakarta')->addHour();
        $start = $since->copy()->setTimezone('Asia/Jakarta')->subHours(8)->max($end->copy()->subDays(92));

        $items = $this->fetchPositions($base, $token);
        for ($from = $start; $from->lt($end); $from = $to) {
            $to = $from->copy()->addHours(167)->min($end);

            foreach (array_chunk($this->plates(), 10) as $plates) {
                array_push($items, ...$this->fetchNotifications($base, $token, $plates, $from, $to));
            }
        }

        return $items;
    }

    /**
     * Posisi terkini semua unit (GET /vehicles/statuses), disaring ke plat yang dipantau.
     * Bila unit punya dua perangkat (GPS dan "- CAM"), dipakai data yang paling baru.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchPositions(string $base, string $token): array
    {
        try {
            $response = Http::withToken($token)->acceptJson()->timeout(30)->get("{$base}/vehicles/statuses");
        } catch (Throwable $e) {
            Log::warning('McEasy: gagal mengambil posisi.', ['exception' => $e->getMessage()]);

            return [];
        }

        if (! $response->successful()) {
            Log::warning('McEasy: API posisi merespons non-2xx.', ['status' => $response->status(), 'message' => $response->json('message')]);

            return [];
        }

        $wanted = array_flip($this->plates());
        $latest = [];
        $extra = [];
        foreach ((array) $response->json('data') as $row) {
            if (! is_array($row)) {
                continue;
            }
            $plate = preg_replace('/\s*-\s*CAM$/i', '', (string) $this->str($row['licensePlate'] ?? null));
            $time = $this->time($row['lastPacket'] ?? null);
            $lat = $this->num($row['latitude'] ?? null);
            $lng = $this->num($row['longitude'] ?? null);
            if (! isset($wanted[$plate]) || $time === null || ! $lat || ! $lng) {
                continue;
            }

            $at = Carbon::parse($time);
            if (isset($latest[$plate]) && $at->lte(Carbon::parse($latest[$plate]['time']))) {
                continue;
            }

            $heading = $this->num($row['direction'] ?? null);
            $latest[$plate] = array_filter([
                'kind' => 'position',
                'id' => 'mcp-'.substr(sha1("{$plate}|{$row['lastPacket']}"), 0, 24),
                'plate' => $plate,
                'time' => $at->setTimezone(config('app.timezone'))->toIso8601String(),
                'lat' => $lat,
                'lng' => $lng,
                'speed' => $this->num($row['speed'] ?? null),
                'heading' => $heading !== null ? (int) $heading : null,
                'ignition' => isset($row['engineOn']) ? (bool) $row['engineOn'] : null,
            ], fn ($v) => $v !== null);
            $extra[$plate] = $this->sensorItems($plate, $row, $at);
        }

        return array_merge(array_values($latest), ...array_values($extra));
    }

    /**
     * Level BBM dari sensor tangki dan kondisi perangkat (baterai, sinyal) dari satu baris status kendaraan.
     * Field yang tidak dikirim McEasy dilewati. Satuan BBM diatur config fuel_unit (liter atau percent).
     *
     * @param  array<string, mixed>  $row
     * @return array<int, array<string, mixed>>
     */
    private function sensorItems(string $plate, array $row, Carbon $at): array
    {
        $time = $at->copy()->setTimezone(config('app.timezone'))->toIso8601String();
        $key = substr(sha1("{$plate}|".($row['lastPacket'] ?? '')), 0, 24);
        $items = [];

        $capacity = $this->num($row['fuelCapacity'] ?? null);
        $raw = $this->num($row['fuelFiltered'] ?? null);
        if ($raw === null && is_array($row['fuel'] ?? null) && $row['fuel'] !== []) {
            $raw = $this->num(end($row['fuel']));
        }
        if ($raw !== null && $raw >= 0) {
            $liters = ($this->config['fuel_unit'] ?? 'percent') === 'percent' ? ($capacity !== null ? $raw / 100 * $capacity : null) : $raw;
            // Nilai di atas kapasitas tangki = sensor atau satuan tidak masuk akal; jangan dipakai.
            if ($liters !== null && ($capacity === null || $capacity <= 0 || $liters <= $capacity * 1.2)) {
                $items[] = ['kind' => 'fuel', 'id' => 'mcf-'.$key, 'plate' => $plate, 'time' => $time, 'level_liters' => round($liters, 2)];
            }
        }

        $battery = $this->num($row['battery'] ?? null);
        $signal = $this->num($row['signalStrength'] ?? null);
        if ($battery !== null || $signal !== null || $capacity !== null) {
            $items[] = array_filter([
                'kind' => 'device_info', 'id' => 'mcd-'.$key, 'plate' => $plate, 'time' => $time,
                'battery' => $battery !== null ? (int) $battery : null, 'signal' => $signal !== null ? (int) $signal : null,
                'fuel_capacity' => $capacity !== null && $capacity > 0 ? $capacity : null,
            ], fn ($v) => $v !== null);
        }

        return $items;
    }

    /**
     * Tautan klip dari McEasy berupa URL S3 bertanda tangan yang cepat kedaluwarsa. Ambil ulang
     * notifikasi di sekitar waktu kejadian dan kembalikan tautan segar untuk alert tersebut.
     */
    public function freshVideoUrl(string $plate, Carbon $at, ?int $alertCode = null): ?string
    {
        return $this->freshMedia($plate, $at, $alertCode)['video'] ?? null;
    }

    /**
     * Tautan video dan foto terbaru untuk satu kejadian (keduanya URL bertanda tangan yang kedaluwarsa).
     *
     * @return array{video: string|null, photo: string|null}|null null = kejadian tidak ditemukan di McEasy
     */
    public function freshMedia(string $plate, Carbon $at, ?int $alertCode = null): ?array
    {
        $base = rtrim((string) ($this->config['base_url'] ?? ''), '/');
        $token = (string) ($this->config['token'] ?? '');
        if ($base === '' || $token === '') {
            return null;
        }

        // Jendela dikirim dalam UTC (akhiran Z): jam WIB dengan Z meleset 7 jam dan hasilnya kosong.
        $from = $at->copy()->setTimezone('UTC')->subMinutes(3);
        $best = null;
        $gap = PHP_INT_MAX;
        foreach ($this->fetchNotifications($base, $token, [$plate], $from, $from->copy()->addMinutes(6)) as $item) {
            if (($item['plate'] ?? null) !== $plate || (empty($item['video_url']) && empty($item['detail']['foto'])) || empty($item['time'])) {
                continue;
            }
            // Beberapa alert bisa terjadi di detik yang sama (mis. kode 90 dan 91): kode yang sama didahulukan.
            $same = $alertCode === null || (int) ($item['detail']['mceasy_alert_code'] ?? 0) === $alertCode;
            $diff = abs(Carbon::parse($item['time'])->diffInSeconds($at, false));
            $score = $diff + ($same ? 0 : 1000);
            if ($diff <= 90 && $score < $gap) {
                $gap = $score;
                $best = ['video' => $item['video_url'] ?? null, 'photo' => $item['detail']['foto'] ?? null];
            }
        }

        return $best;
    }

    /** @param array<int, string> $plates @return array<int, array<string, mixed>> */
    private function fetchNotifications(string $base, string $token, array $plates, Carbon $from, Carbon $to): array
    {
        // Unit berkamera terdaftar dua kali di McEasy: "B 1 XX" (GPS) dan "B 1 XX - CAM".
        $plateQuery = collect($plates)->flatMap(fn (string $p) => [$p, "{$p} - CAM"])
            ->map(fn (string $p) => 'licensePlate='.rawurlencode($p))->implode('&');
        $items = [];
        $page = 1;

        do {
            $query = $plateQuery.'&'.http_build_query([
                'startDate' => $from->format('Y-m-d\\TH:i:s.000\\Z'),
                'endDate' => $to->format('Y-m-d\\TH:i:s.000\\Z'),
                'limit' => 100,
                'page' => $page,
            ]);

            try {
                $response = Http::withToken($token)->acceptJson()->timeout(30)->get("{$base}/notifications?{$query}");
            } catch (Throwable $e) {
                Log::warning('McEasy: gagal menghubungi API.', ['exception' => $e->getMessage()]);

                return $items;
            }

            if (! $response->successful()) {
                Log::warning('McEasy: API merespons non-2xx.', ['status' => $response->status(), 'message' => $response->json('message'), 'plates' => $plates]);

                break;
            }

            foreach ($response->json('data.paginated_result') ?? [] as $row) {
                if ($item = $this->fromNotification($row)) {
                    $items[] = $item;
                }
            }
        } while ($page++ < min((int) $response->json('metadata.total_page', 1), 100));

        return $items;
    }

    /** @return array<int, string> Plat yang ditarik: TELEMATICS_MCEASY_PLATES, atau seluruh armada bila kosong. */
    private function plates(): array
    {
        $only = array_values(array_filter(array_map('trim', explode(',', (string) ($this->config['plates'] ?? '')))));

        return $only !== [] ? $only : Fleet::query()->whereNotNull('plate_number')->pluck('plate_number')->all();
    }

    /** @param array<string, mixed> $row @return array<string, mixed>|null */
    private function fromNotification(array $row): ?array
    {
        $alertCode = (int) ($row['alertCode'] ?? 0);
        $override = $this->config['alert_code_overrides'][$alertCode] ?? null;
        $code = $override ?? ($alertCode === 4 && ! empty($this->config['door_as_manhole']) ? 'manhole_open' : (self::ALERT_CODES[$alertCode] ?? null));
        $rawPlate = $this->str($row['licensePlate'] ?? null);
        $time = $this->time($row['date'] ?? null);
        if (! $code || $rawPlate === null || $time === null) {
            return null;
        }

        $video = $row['video'][0] ?? null;

        return array_filter([
            'kind' => 'event',
            'id' => 'mcn-'.substr(sha1("{$alertCode}|{$rawPlate}|{$row['date']}"), 0, 24),
            'code' => $code,
            'plate' => preg_replace('/\s*-\s*CAM$/i', '', $rawPlate),
            'time' => Carbon::parse($time)->setTimezone(config('app.timezone'))->toIso8601String(),
            'lat' => $this->num($row['latitude'] ?? null),
            'lng' => $this->num($row['longitude'] ?? null),
            'video_url' => is_string($video) && str_starts_with($video, 'http') ? $video : null,
            'detail' => array_filter([
                'mceasy_alert_code' => $alertCode,
                'mceasy_event' => $row['alertType'] ?? null,
                'mceasy_driver_name' => $row['driverName'] ?? null,
                'batas' => $row['threshold'] ?? null,
                'aktual' => $row['actual'] ?? null,
                'foto' => $row['image'][0] ?? null,
                'geofence' => implode(', ', array_filter((array) ($row['geolocation'] ?? []), 'is_string')),
            ]),
        ], fn ($v) => $v !== null);
    }

    /** McEasy hanya menyediakan VoIP/webview; tidak ada TTS maupun gateway WebSocket. */
    public function voiceSupported(): bool
    {
        return false;
    }

    /**
     * Halaman riwayat video McEasy (Trackvision /webview/video-history). Alamat dasar dan token
     * diturunkan dari TELEMATICS_MCEASY_LIVE_URL, atau diisi sendiri lewat TELEMATICS_MCEASY_HISTORY_URL.
     */
    public function videoHistoryUrl(TelematicsDevice $device, int $channel, Carbon $start, Carbon $end): ?string
    {
        $template = (string) ($this->config['history_url_template'] ?? '');
        if ($template === '') {
            $template = str_replace('/webview/livestream', '/webview/video-history', (string) ($this->config['live_url_template'] ?? ''));
        }
        if ($template === '' || ! str_contains($template, '/webview/video-history')) {
            return null;
        }

        $parts = parse_url(str_replace(['{device_id}', '{plate}'], [rawurlencode($device->device_id), rawurlencode($device->plate)], $template));
        parse_str($parts['query'] ?? '', $query);
        $query = array_merge($query, [
            'imei' => $device->device_id, 'channel' => $channel,
            'startTime' => $start->format('Y-m-d\TH:i:s'), 'endTime' => $end->format('Y-m-d\TH:i:s'),
        ]);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').($parts['path'] ?? '').'?'.http_build_query($query);
    }

    public function sendVoice(TelematicsDevice $device, string $text): bool
    {
        return false;
    }

    /**
     * Bicara ke kabin lewat webview VoIP Trackvision (/webview/voip?imei&token). Alamat diturunkan dari
     * TELEMATICS_MCEASY_LIVE_URL (token sama), atau diisi sendiri lewat TELEMATICS_MCEASY_VOIP_URL.
     * Ditampilkan di iframe dengan izin mikrofon; WebSocket tidak dipakai.
     */
    public function intercom(TelematicsDevice $device): ?array
    {
        $template = (string) ($this->config['voip_url_template'] ?? '');
        if ($template === '') {
            $template = str_replace('/webview/livestream', '/webview/voip', (string) ($this->config['live_url_template'] ?? ''));
        }
        if ($template === '' || ! str_contains($template, '/webview/voip')) {
            return null;
        }

        $parts = parse_url(str_replace(['{device_id}', '{plate}'], [rawurlencode($device->device_id), rawurlencode($device->plate)], $template));
        parse_str($parts['query'] ?? '', $query);
        unset($query['channel'], $query['licensePlate']);
        $query['imei'] = $device->device_id;

        return [
            'type' => 'iframe', 'format' => 'voip',
            'url' => ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').($parts['path'] ?? '').'?'.http_build_query($query),
        ];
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
