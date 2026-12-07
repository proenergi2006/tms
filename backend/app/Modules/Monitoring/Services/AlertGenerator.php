<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Fleet\Models\Fleet;
use App\Modules\FleetMonitoring\Services\FleetMonitoringService;
use App\Modules\MasterData\Models\Driver;
use App\Modules\Monitoring\Models\TelematicsDevice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Pembangkit alert berkala (command monitoring:evaluate): kondisi yang tidak
 * dipicu satu event perangkat, yaitu perangkat offline, SOS & perilaku dari
 * POD PWA, ETA terlambat, dan servis terlewat. Alert dari perangkat (DMS,
 * BBM, stop, dll.) dibuat langsung saat data masuk (lihat TelematicsIngestService).
 */
class AlertGenerator
{
    public function __construct(
        private readonly AlertService $alerts,
        private readonly SettingsService $settings,
        private readonly FleetMonitoringService $positions,
    ) {}

    /** @return array<string, int> jumlah alert baru per jenis */
    public function run(): array
    {
        $th = $this->settings->get('thresholds');
        $new = ['device_offline' => 0, 'speeding' => 0, 'unscheduled_stop' => 0, 'sos' => 0, 'eta_late' => 0, 'service_overdue' => 0];

        // 1. Perangkat offline
        foreach (TelematicsDevice::query()->where('last_seen_at', '<', now()->subMinutes($th['device_offline_minutes']))->get() as $d) {
            $minutes = (int) $d->last_seen_at->diffInMinutes(now());
            [$a, $isNew] = $this->alerts->raise([
                'type' => 'device_offline', 'severity' => 'high', 'title' => "Device offline {$minutes} menit", 'plate' => $d->plate, 'source' => 'vendor',
                'detail' => ['device_id' => $d->device_id, 'terakhir_terlihat' => $d->last_seen_at->toIso8601String()], 'dedupe_key' => "offline:{$d->plate}",
                'occurred_at' => $d->last_seen_at->copy()->addMinutes($th['device_offline_minutes']),
            ]);
            $new['device_offline'] += $isNew ? 1 : 0;
            if ($minutes > $th['device_offline_minutes'] * 4 && $a->severity !== 'critical') {
                $a->update(['severity' => 'critical', 'title' => "Device offline {$minutes} menit (eskalasi)"]);
            }
        }

        // 2. Perilaku dari POD PWA — hanya untuk unit TANPA perangkat (yang punya perangkat dinilai dari data alat)
        $withDevice = TelematicsDevice::query()->pluck('plate')->all();
        foreach ($this->positions->allPositions() ?? [] as $p) {
            $plate = $p['kendaraan_plat'] ?? null;
            if ($plate !== null && in_array($plate, $withDevice, true)) {
                continue;
            }
            $who = ['plate' => $plate, 'syop_driver_id' => $p['driver']['syop_driver_id'] ?? null, 'driver_name' => $p['driver']['nama'] ?? null, 'id_dsd' => $p['id_dsd'] ?? null,
                'latitude' => $p['latitude'] ?? null, 'longitude' => $p['longitude'] ?? null, 'source' => 'pwa', 'branch_id' => $p['driver']['branch']['id'] ?? null];
            if (! empty($p['is_speeding'])) {
                [, $n] = $this->alerts->raise($who + ['type' => 'speeding', 'severity' => 'medium', 'title' => 'Ngebut '.round((float) $p['current_speed_kmh']).' km/jam', 'occurred_at' => $p['recorded_at'] ?? now(), 'dedupe_key' => "speed:{$p['id_dsd']}:".now()->format('YmdH')]);
                $new['speeding'] += $n ? 1 : 0;
            }
            foreach ($p['stops'] ?? [] as $stop) {
                [, $n] = $this->alerts->raise($who + ['type' => 'unscheduled_stop', 'severity' => 'high', 'title' => 'Stop tidak terjadwal '.$stop['duration_minutes'].' menit', 'occurred_at' => $stop['started_at'], 'dedupe_key' => "stop:{$p['id_dsd']}:".Carbon::parse($stop['started_at'])->timestamp,
                    'detail' => ['kemungkinan_app_ditutup' => $stop['likely_app_backgrounded'] ?? false]]);
                $new['unscheduled_stop'] += $n ? 1 : 0;
            }
        }

        // 3. SOS dari app driver
        [$base, $key] = [config('services.ospod.base_url'), config('services.ospod.tms_api_key')];
        if ($base && $key) {
            try {
                $r = Http::withHeaders(['X-TMS-Api-Key' => $key])->timeout(8)->get(rtrim($base, '/').'/tms/sos-alerts');
                foreach ($r->successful() ? ($r->json('data') ?? []) : [] as $s) {
                    [, $n] = $this->alerts->raise([
                        'type' => 'sos', 'severity' => 'critical', 'title' => 'SOS dari driver'.(! empty($s['note']) ? ': '.$s['note'] : ''), 'source' => 'pwa',
                        'syop_driver_id' => $s['driver']['syop_driver_id'] ?? null, 'driver_name' => $s['driver']['nama'] ?? null, 'id_dsd' => $s['shipment']['id_dsd'] ?? null,
                        'latitude' => $s['latitude'], 'longitude' => $s['longitude'], 'occurred_at' => $s['created_at'], 'dedupe_key' => 'sos:'.$s['id'],
                    ]);
                    $new['sos'] += $n ? 1 : 0;
                }

                // 4. ETA terlambat — pengiriman berjalan yang melewati ETA + toleransi
                $s = Http::withHeaders(['X-TMS-Api-Key' => $key])->timeout(10)->get(rtrim($base, '/').'/tms/shipments', ['status' => 'open', 'per_page' => 100]);
                foreach ($s->successful() ? ($s->json('data') ?? []) : [] as $ship) {
                    $eta = $ship['sla']['estimasi_tiba'] ?? null;
                    if (($ship['status_detail'] ?? 'open') === 'open' || ! $eta) {
                        continue;
                    }
                    $late = (int) Carbon::parse($eta)->diffInMinutes(now(), false);
                    $key2 = 'eta:'.$ship['id_dsd'];
                    if ($late > $th['eta_late_minutes']) {
                        [, $n] = $this->alerts->raise([
                            'type' => 'eta_late', 'severity' => 'high', 'title' => "ETA terlambat {$late} menit", 'source' => 'system', 'plate' => $ship['kendaraan'], 'id_dsd' => $ship['id_dsd'],
                            'syop_driver_id' => $ship['driver']['syop_driver_id'] ?? null, 'driver_name' => $ship['driver']['nama'] ?? null, 'occurred_at' => Carbon::parse($eta)->addMinutes($th['eta_late_minutes']),
                            'detail' => ['no_spj' => $ship['no_spj'], 'customer' => $ship['customer']], 'dedupe_key' => $key2,
                            'branch_id' => $ship['driver']['branch']['id'] ?? Driver::query()->where('syop_driver_id', $ship['driver']['syop_driver_id'] ?? 0)->value('branch_id'),
                        ]);
                        $new['eta_late'] += $n ? 1 : 0;
                    }
                }
            } catch (Throwable) {
                // OSPOD tidak terjangkau: lewati bagian ini, alert lain tetap jalan
            }
        }

        // 5. Servis terlewat
        foreach (Fleet::query()->where('status', '!=', 'nonaktif')->get() as $f) {
            $reasons = $f->serviceDueReasons();
            if ($reasons === []) {
                $this->alerts->autoClose("service:{$f->id}", 'Servis sudah dilakukan');

                continue;
            }
            [, $n] = $this->alerts->raise(['type' => 'service_overdue', 'severity' => 'medium', 'title' => 'Jadwal servis terlewat ('.implode(', ', $reasons).')', 'plate' => $f->plate_number, 'branch_id' => $f->branch_id, 'source' => 'system', 'dedupe_key' => "service:{$f->id}", 'detail' => ['alasan' => $reasons]]);
            $new['service_overdue'] += $n ? 1 : 0;
        }

        return $new;
    }
}
