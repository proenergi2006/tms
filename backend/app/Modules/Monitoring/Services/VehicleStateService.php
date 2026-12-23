<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Fleet\Models\Fleet;
use App\Modules\Monitoring\Models\DriverUnitSession;
use App\Modules\Monitoring\Models\FuelReading;
use App\Modules\Monitoring\Models\VehiclePosition;
use App\Modules\Monitoring\Models\VehicleState;
use Illuminate\Support\Carbon;

/**
 * Mesin kondisi kendaraan dari aliran posisi/BBM perangkat: berhenti, idle
 * (mesin hidup diam), mengemudi tanpa jeda, unit jalan tanpa login, dan
 * penurunan BBM — masing-masing menghasilkan alert (dan event penilaian
 * bila terkait perilaku driver). Ambang dari SettingsService.
 */
class VehicleStateService
{
    public function __construct(
        private readonly GeofenceService $geofences,
        private readonly AlertService $alerts,
        private readonly SettingsService $settings,
        private readonly ScoreEventBridge $bridge,
        private readonly DriverAttributionService $attribution,
    ) {}

    public function applyPosition(string $plate, Carbon $at, float $lat, float $lng, ?float $speed, ?bool $ignition, ?int $deviceDriverId = null, ?int $heading = null): void
    {
        VehiclePosition::query()->create([
            'plate' => $plate, 'recorded_at' => $at, 'latitude' => $lat, 'longitude' => $lng,
            'speed_kmh' => $speed, 'heading' => $heading, 'ignition' => $ignition,
        ]);

        $state = VehicleState::query()->firstOrNew(['plate' => $plate]);
        if ($state->last_position_at !== null && $at->lt($state->last_position_at)) {
            return; // data terlambat/tidak berurutan — disimpan di riwayat, tak mengubah kondisi terkini
        }

        $t = $this->settings->get('thresholds');
        $still = ($speed ?? 0) <= 3;
        $moving = ($speed ?? 0) > 5;

        if ($still) {
            $state->stopped_since ??= $at;
        } else {
            if ($state->stopped_since !== null && $state->stopped_since->diffInMinutes($at) >= $t['rest_minutes']) {
                $state->driving_since = null; // istirahat cukup → hitungan mengemudi mulai ulang
            }
            $state->stopped_since = null;
        }
        if ($moving && $state->driving_since === null) {
            $state->driving_since = $at;
        }
        $state->idle_since = ($still && $ignition === true) ? ($state->idle_since ?? $at) : null;

        $geo = $this->geofences->containing($lat, $lng);
        $state->fill([
            'branch_id' => Fleet::query()->where('plate_number', $plate)->value('branch_id'),
            'last_position_at' => $at, 'latitude' => $lat, 'longitude' => $lng, 'speed_kmh' => $speed,
            'ignition' => $ignition, 'geofence_id' => $geo?->id,
        ])->save();

        if ($at->lt(now()->subHours(2))) {
            return; // isi ulang data lama: jangan memicu alert
        }

        $this->evaluate($state, $at, $geo?->type, $deviceDriverId, $t);
    }

    /** @param array<string, mixed> $t */
    private function evaluate(VehicleState $s, Carbon $at, ?string $geoType, ?int $driverId, array $t): void
    {
        $plate = $s->plate;
        $loc = ['latitude' => $s->latitude, 'longitude' => $s->longitude, 'plate' => $plate, 'occurred_at' => $at, 'source' => 'vendor'];

        if ($s->stopped_since !== null && $s->stopped_since->diffInMinutes($at) >= $t['stop_minutes']
            && ! in_array($geoType, ['pool', 'depot', 'terminal', 'customer', 'site', 'rest_area'], true)) {
            $who = $this->bridge->record('vendor', "stop:{$plate}:{$s->stopped_since->timestamp}", 'long_stop', $plate, $at, $driverId, ['latitude' => $s->latitude, 'longitude' => $s->longitude]);
            if ($who['id_dsd'] !== null) { // hanya relevan bila sedang membawa SPJ
                $this->alerts->raise($loc + [
                    'type' => 'unscheduled_stop', 'severity' => 'high', 'title' => 'Stop tidak terjadwal '.$s->stopped_since->diffInMinutes($at).' menit',
                    'syop_driver_id' => $who['driver_id'], 'driver_name' => $who['driver_name'], 'id_dsd' => $who['id_dsd'],
                    'dedupe_key' => "stop:{$plate}:{$s->stopped_since->timestamp}", 'detail' => ['di_luar_geofence' => true],
                ]);
            }
        }

        if ($s->idle_since !== null && $s->idle_since->diffInMinutes($at) >= $t['idle_minutes']) {
            $who = $this->bridge->record('vendor', "idle:{$plate}:{$s->idle_since->timestamp}", 'idle_over_15_min', $plate, $at, $driverId, ['detail' => ['menit' => $s->idle_since->diffInMinutes($at)]]);
            $this->alerts->raise($loc + [
                'type' => 'idle_engine_on', 'severity' => 'medium', 'title' => 'Idle mesin hidup '.$s->idle_since->diffInMinutes($at).' menit',
                'syop_driver_id' => $who['driver_id'], 'driver_name' => $who['driver_name'], 'id_dsd' => $who['id_dsd'],
                'dedupe_key' => "idle:{$plate}:{$s->idle_since->timestamp}",
            ]);
        }

        if ($s->driving_since !== null && $s->driving_since->diffInMinutes($at) >= $t['continuous_driving_hours'] * 60) {
            $who = $this->bridge->record('vendor', "drive:{$plate}:{$s->driving_since->timestamp}", 'continuous_driving', $plate, $at, $driverId, ['detail' => ['jam' => round($s->driving_since->diffInMinutes($at) / 60, 1)]]);
            $this->alerts->raise($loc + [
                'type' => 'continuous_driving', 'severity' => 'high', 'title' => 'Mengemudi > '.$t['continuous_driving_hours'].' jam tanpa istirahat',
                'syop_driver_id' => $who['driver_id'], 'driver_name' => $who['driver_name'], 'id_dsd' => $who['id_dsd'],
                'dedupe_key' => "drive:{$plate}:{$s->driving_since->timestamp}",
            ]);
        }

        // BR-06: unit berjalan tanpa login driver
        if (($s->speed_kmh ?? 0) > 5 && $s->ignition !== false && $driverId === null
            && ! DriverUnitSession::query()->where('plate', $plate)->whereNull('logout_at')->exists()) {
            $this->alerts->raise($loc + [
                'type' => 'unit_without_login', 'severity' => 'medium', 'title' => 'Unit berjalan tanpa login driver',
                'dedupe_key' => "nologin:{$plate}:{$at->toDateString()}",
            ]);
        }
    }

    public function applyDeviceInfo(string $plate, Carbon $at, ?int $battery, ?int $signal, ?float $capacity): void
    {
        $state = VehicleState::query()->firstOrNew(['plate' => $plate]);
        if ($state->device_info_at !== null && $at->lt($state->device_info_at)) {
            return; // data lama jangan menimpa yang lebih baru
        }
        $state->forceFill(array_filter([
            'device_battery' => $battery, 'device_signal' => $signal, 'fuel_capacity_liters' => $capacity, 'device_info_at' => $at,
        ], fn ($v) => $v !== null))->save();
    }

    public function applyFuel(string $plate, Carbon $at, ?float $level, ?int $rpm, ?float $odometer, ?float $engineHours): void
    {
        FuelReading::query()->create(['plate' => $plate, 'recorded_at' => $at, 'level_liters' => $level, 'rpm' => $rpm, 'odometer_km' => $odometer, 'engine_hours' => $engineHours]);
        if ($level === null) {
            return;
        }

        $t = $this->settings->get('thresholds');
        $state = VehicleState::query()->firstOrNew(['plate' => $plate]);
        $previous = FuelReading::query()->where('plate', $plate)->where('recorded_at', '<', $at)
            ->where('recorded_at', '>=', $at->copy()->subMinutes($t['fuel_drop_window_minutes']))
            ->whereNotNull('level_liters')->orderByDesc('recorded_at')->first();

        if ($state->last_position_at === null || $at->gte($state->last_position_at->copy()->subHours(1))) {
            $state->fuel_level_liters = $level;
            $state->save();
        }

        if ($previous === null || $at->lt(now()->subHours(2))) {
            return;
        }
        $drop = (float) $previous->level_liters - $level;
        $geo = $state->latitude !== null ? $this->geofences->containing((float) $state->latitude, (float) $state->longitude) : null;

        if ($drop >= $t['fuel_drop_liters'] && ! $this->geofences->isOfficial($geo)) {
            $who = $this->attribution->resolve($plate, $at);
            $this->alerts->raise([
                'type' => 'fuel_drop', 'severity' => 'critical', 'plate' => $plate, 'occurred_at' => $at, 'source' => 'vendor',
                'title' => 'Penurunan level BBM di luar lokasi resmi', 'latitude' => $state->latitude, 'longitude' => $state->longitude,
                'syop_driver_id' => $who['driver_id'], 'driver_name' => $who['driver_name'], 'id_dsd' => $who['id_dsd'],
                'detail' => ['turun_liter' => round($drop, 1), 'dalam_menit' => $previous->recorded_at->diffInMinutes($at)],
                'dedupe_key' => "fueldrop:{$plate}:{$at->timestamp}",
            ]);
        }

        // Kenaikan mendadak di luar lokasi resmi: pengisian yang tidak tercatat atau pengisian dari sumber lain.
        if (-$drop >= $t['fuel_drop_liters'] && ! $this->geofences->isOfficial($geo)) {
            $who = $this->attribution->resolve($plate, $at);
            $this->alerts->raise([
                'type' => 'fuel_rise', 'severity' => 'medium', 'plate' => $plate, 'occurred_at' => $at, 'source' => 'vendor',
                'title' => 'Kenaikan level BBM di luar lokasi resmi', 'latitude' => $state->latitude, 'longitude' => $state->longitude,
                'syop_driver_id' => $who['driver_id'], 'driver_name' => $who['driver_name'], 'id_dsd' => $who['id_dsd'],
                'detail' => ['naik_liter' => round(-$drop, 1), 'dalam_menit' => $previous->recorded_at->diffInMinutes($at)],
                'dedupe_key' => "fuelrise:{$plate}:{$at->timestamp}",
            ]);
        }
    }
}
