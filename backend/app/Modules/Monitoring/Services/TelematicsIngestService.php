<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Fleet\Models\Fleet;
use App\Modules\Monitoring\Models\DriverUnitSession;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Models\TelematicsEventMap;
use App\Modules\Monitoring\Models\TelematicsRawEvent;
use App\Modules\Monitoring\Models\TripFact;
use App\Modules\Monitoring\Models\TripTelematics;
use App\Modules\Monitoring\Telematics\EventCatalog;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Pintu masuk SATU jalur untuk semua data perangkat (webhook maupun tarik REST):
 * item kanonik → raw (idempoten) → device, posisi/BBM/trip/sesi/kesehatan/event.
 * Satu item yang rusak tidak menggagalkan item lain dalam batch.
 */
class TelematicsIngestService
{
    public function __construct(
        private readonly VehicleStateService $states,
        private readonly AlertService $alerts,
        private readonly GeofenceService $geofences,
        private readonly ScoreEventBridge $bridge,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{received: int, duplicates: int, failed: int}
     */
    public function handleBatch(string $vendor, array $items): array
    {
        $result = ['received' => 0, 'duplicates' => 0, 'failed' => 0];

        foreach ($items as $item) {
            $id = (string) ($item['id'] ?? '');
            $kind = (string) ($item['kind'] ?? '');
            if ($id === '' || $kind === '') {
                $result['failed']++;

                continue;
            }

            $raw = TelematicsRawEvent::query()->firstOrCreate(
                ['vendor' => $vendor, 'external_id' => $kind.':'.$id],
                ['kind' => $kind, 'payload' => $item, 'received_at' => now()],
            );
            // Item yang sebelumnya gagal diproses dicoba lagi; yang sudah berhasil dilewati.
            if (! $raw->wasRecentlyCreated && $raw->error === null) {
                $result['duplicates']++;

                continue;
            }

            try {
                $this->process($vendor, $kind, $item);
                $raw->update(['processed_at' => now(), 'error' => null]);
                $result['received']++;
            } catch (Throwable $e) {
                $raw->update(['error' => mb_substr($e->getMessage(), 0, 290)]);
                $result['failed']++;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $i */
    private function process(string $vendor, string $kind, array $i): void
    {
        $plate = isset($i['plate']) ? (string) $i['plate'] : null;
        $time = Carbon::parse($i['time'] ?? $i['start'] ?? now());

        if ($plate && ! empty($i['device_id'])) {
            $this->touchDevice($vendor, (string) $i['device_id'], $plate, $time, $i['camera_status'] ?? null);
        }

        match ($kind) {
            'position' => $this->states->applyPosition($plate, $time, (float) $i['lat'], (float) $i['lng'], isset($i['speed']) ? (float) $i['speed'] : null, $i['ignition'] ?? null, isset($i['driver_id']) ? (int) $i['driver_id'] : null, $i['heading'] ?? null),
            'fuel' => $this->states->applyFuel($plate, $time, isset($i['level_liters']) ? (float) $i['level_liters'] : null, $i['rpm'] ?? null, isset($i['odometer_km']) ? (float) $i['odometer_km'] : null, isset($i['engine_hours']) ? (float) $i['engine_hours'] : null),
            'device_info' => $this->states->applyDeviceInfo($plate, $time, isset($i['battery']) ? (int) $i['battery'] : null, isset($i['signal']) ? (int) $i['signal'] : null, isset($i['fuel_capacity']) ? (float) $i['fuel_capacity'] : null),
            'trip' => $this->trip($plate, $i),
            'session' => $this->session($plate, $i, $time),
            'health' => $this->health($plate, $i, $time),
            'event' => $this->event($vendor, $plate, $i, $time),
            default => throw new \InvalidArgumentException("kind tidak dikenal: {$kind}"),
        };
    }

    private function touchDevice(string $vendor, string $deviceId, string $plate, Carbon $at, ?string $camera): void
    {
        $device = TelematicsDevice::query()->firstOrNew(['vendor' => $vendor, 'device_id' => $deviceId]);
        $device->plate = $plate;
        $device->fleet_id ??= Fleet::query()->where('plate_number', $plate)->value('id');
        if ($device->last_seen_at === null || $at->gt($device->last_seen_at)) {
            $device->last_seen_at = $at;
        }
        if ($camera !== null) {
            $device->camera_status = $camera;
        }
        $device->save();
        $this->alerts->autoClose("offline:{$plate}", 'Perangkat online kembali');
    }

    /** @param array<string, mixed> $i */
    private function trip(?string $plate, array $i): void
    {
        $start = Carbon::parse($i['start']);
        TripTelematics::query()->updateOrCreate(['plate' => $plate, 'started_at' => $start], [
            'ended_at' => isset($i['end']) ? Carbon::parse($i['end']) : null, 'distance_km' => $i['distance_km'] ?? null,
            'fuel_liters' => $i['fuel_liters'] ?? null, 'idle_minutes' => $i['idle_minutes'] ?? null, 'max_speed_kmh' => $i['max_speed'] ?? null,
            'id_dsd' => TripFact::query()->where('plate', $plate)->where('started_at', '<=', $start->copy()->addHour())
                ->where('started_at', '>=', $start->copy()->subHours(3))->orderByDesc('started_at')->value('id_dsd'),
        ]);
    }

    /** @param array<string, mixed> $i */
    private function session(?string $plate, array $i, Carbon $time): void
    {
        DriverUnitSession::query()->where('plate', $plate)->whereNull('logout_at')->where('login_at', '<=', $time)->update(['logout_at' => $time]);

        if (($i['action'] ?? 'login') === 'login') {
            DriverUnitSession::query()->create([
                'syop_driver_id' => (int) $i['driver_id'], 'plate' => $plate, 'device_id' => $i['device_id'] ?? null,
                'login_at' => $time, 'source' => $i['source'] ?? 'rfid',
            ]);
            $this->alerts->autoClose("nologin:{$plate}:{$time->toDateString()}", 'Driver sudah login');
        }
    }

    /** @param array<string, mixed> $i */
    private function health(?string $plate, array $i, Carbon $time): void
    {
        if (($i['camera_status'] ?? 'ok') === 'blocked') {
            $this->event('health', $plate, ['id' => 'cam-'.$time->timestamp, 'code' => 'camera_blocked', 'device_id' => $i['device_id'] ?? null], $time);
        } else {
            $this->alerts->autoClose("camera:{$plate}", 'Kamera normal kembali');
        }
    }

    /** @param array<string, mixed> $i */
    private function event(string $vendor, ?string $plate, array $i, Carbon $time): void
    {
        $code = strtolower((string) ($i['code'] ?? ''));
        $map = TelematicsEventMap::query()->where('vendor', $vendor)->where('vendor_code', $code)->first()
            ?? TelematicsEventMap::query()->where('vendor', 'generic')->where('vendor_code', $code)->first();
        $default = EventCatalog::DEFAULT[$code] ?? null;
        if ($map === null && $default === null) {
            throw new \InvalidArgumentException("kode event tidak dikenal: {$code}");
        }

        $type = $map->event_type ?? $default[0];
        $level = $map->level ?? $default[1];
        $severity = $map ? $map->alert_severity : $default[2];
        $title = $default[3] ?? ucfirst(str_replace('_', ' ', $type));
        $lat = isset($i['lat']) ? (float) $i['lat'] : null;
        $lng = isset($i['lng']) ? (float) $i['lng'] : null;
        $extra = ['latitude' => $lat, 'longitude' => $lng, 'speed_kmh' => $i['speed'] ?? null, 'detail' => ($i['detail'] ?? []) + array_filter(['video_url' => $i['video_url'] ?? null])];

        // Aktivitas BBM (man hole / bottom loading) hanya pelanggaran di LUAR lokasi resmi.
        if (in_array($type, ['manhole_open', 'bottom_loading'], true)) {
            if ($lat !== null && $this->geofences->isOfficial($this->geofences->containing($lat, $lng))) {
                return;
            }
            $type = $type === 'manhole_open' ? 'manhole_outside_geofence' : 'bottom_loading_unauthorized';
            $severity = 'critical';
        }

        $who = $type === 'sos'
            ? $this->bridge->record('vendor', "{$vendor}:{$i['id']}", 'sos_noscore', $plate, $time, isset($i['driver_id']) ? (int) $i['driver_id'] : null)
            : $this->bridge->record('vendor', "{$vendor}:{$i['id']}", $type, $plate, $time, isset($i['driver_id']) ? (int) $i['driver_id'] : null, $extra);

        if ($severity !== null) {
            $this->alerts->raise([
                'type' => $type, 'severity' => $severity, 'title' => $title, 'source' => 'vendor', 'plate' => $plate,
                'syop_driver_id' => $who['driver_id'], 'driver_name' => $who['driver_name'], 'id_dsd' => $who['id_dsd'],
                'latitude' => $lat, 'longitude' => $lng, 'video_url' => $i['video_url'] ?? null, 'occurred_at' => $time,
                'detail' => ($i['detail'] ?? []) + ['level' => $level, 'atribusi' => $who['source'], 'perlu_konfirmasi' => $who['needs_confirmation'], 'kecepatan' => $i['speed'] ?? null],
                'dedupe_key' => "evt:{$vendor}:{$i['id']}",
            ]);
        }
    }
}
