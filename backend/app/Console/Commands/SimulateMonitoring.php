<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\DriverScoring\Models\DriverMonthlyScore;
use App\Modules\DriverScoring\Models\DriverScoreEvent;
use App\Modules\DriverScoring\Models\DriverTripScore;
use App\Modules\DriverScoring\Services\DriverScoringService;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Fleet\Models\FleetDowntime;
use App\Modules\Fleet\Models\FleetRevenue;
use App\Modules\Fleet\Models\OperationalCost;
use App\Modules\Maintenance\Models\Request as MaintenanceRequest;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\CostType;
use App\Modules\MasterData\Models\Driver;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\CustomerComplaint;
use App\Modules\Monitoring\Models\CustomerProfile;
use App\Modules\Monitoring\Models\DashboardSetting;
use App\Modules\Monitoring\Models\DriverCoaching;
use App\Modules\Monitoring\Models\Geofence;
use App\Modules\Monitoring\Models\MonitoringShift;
use App\Modules\Monitoring\Models\ShiftAssignment;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Models\TripFact;
use App\Modules\Monitoring\Models\TripTelematics;
use App\Modules\Monitoring\Models\VehicleState;
use App\Modules\Monitoring\Services\AlertService;
use App\Modules\Monitoring\Services\SettingsService;
use App\Modules\Monitoring\Services\TelematicsIngestService;
use App\Modules\Monitoring\Models\Route;
use App\Modules\Monitoring\Services\RouteService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * SIMULATOR data uji — mengisi dashboard dengan data contoh lewat jalur ingest
 * YANG SAMA dengan perangkat vendor (event → alert + penilaian), supaya
 * dashboard bisa dilihat/didemokan sebelum hardware terpasang. Semua data
 * ditandai simulasi (badge SIMULASI di layar) dan bisa dibersihkan (--purge).
 * DITOLAK di produksi. Jangan dijalankan di database yang berisi data nyata.
 */
class SimulateMonitoring extends Command
{
    protected $signature = 'monitoring:simulate {--branches=SMD,JKT : Kode cabang, pisah koma} {--weeks=8} {--purge : Hapus data simulasi} {--confirm : Wajib, tanda paham ini data palsu}';

    protected $description = 'Isi dashboard dengan data SIMULASI (non-produksi) lewat jalur ingest perangkat; --purge untuk membersihkan.';

    private int $dsd = 810000;

    /** @var array<string, array<int, int>> */
    private array $ids = ['downtimes' => [], 'revenues' => [], 'costs' => [], 'requests' => []];

    public function handle(SettingsService $settings, TelematicsIngestService $ingest, AlertService $alerts, DriverScoringService $scoring): int
    {
        if (app()->environment('production') || ! $this->option('confirm')) {
            $this->error('Ditolak: hanya non-produksi dan wajib --confirm (ini membuat data PALSU).');

            return self::FAILURE;
        }
        if ($this->option('purge')) {
            return $this->purge($settings);
        }

        mt_srand(2027);
        $weeks = max(2, (int) $this->option('weeks'));
        $branches = Branch::query()->whereIn('code', explode(',', (string) $this->option('branches')))->get();
        if ($branches->isEmpty()) {
            $this->error('Cabang tidak ditemukan.');

            return self::FAILURE;
        }

        $settings->set('simulation', true);
        $settings->set('markers', [['date' => now()->subWeeks(5)->startOfWeek()->toDateString(), 'label' => 'Alert DMS & coaching aktif']]);

        $segments = ['tambang', 'tambang', 'industri', 'perkebunan', 'marine', 'industri'];
        $customers = [];
        foreach (range(0, 5) as $i) {
            $name = 'Customer SIM-'.chr(65 + $i);
            $customers[] = $name;
            CustomerProfile::query()->updateOrCreate(['customer_name' => $name], ['segment' => $segments[$i], 'window_start' => '08:00', 'window_end' => ['12:00', '12:00', '13:00', '11:00', '15:00', '14:00'][$i]]);
        }

        $allTrips = [];

        try {
            foreach ($branches as $branch) {
                $this->info("Cabang {$branch->code}…");
                $allTrips = array_merge($allTrips, $this->simulateBranch($branch, $customers, $weeks, $ingest, $alerts));
            }
        } finally {
            DashboardSetting::query()->updateOrCreate(['key' => 'simulation_ids'], ['value' => $this->ids]); // purge tetap bisa bersih walau gagal di tengah
        }

        $this->info('Menghitung ulang skor driver…');
        $scoring->recomputeTrips(array_values(array_unique($allTrips)));
        DashboardSetting::query()->updateOrCreate(['key' => 'simulation_ids'], ['value' => $this->ids]);

        $this->info('Selesai. Trip: '.count($allTrips).', alert terbuka: '.Alert::where('status', '!=', 'CLOSED')->count().', event: '.DriverScoreEvent::where('source', 'vendor')->count());

        return self::SUCCESS;
    }

    /** @param array<int, string> $customers @return array<int, int> id_dsd */
    private function simulateBranch(Branch $branch, array $customers, int $weeks, TelematicsIngestService $ingest, AlertService $alerts): array
    {
        [$lat0, $lng0] = ['SMD' => [-0.502, 117.153], 'JKT' => [-6.2088, 106.8456], 'SBY' => [-7.2575, 112.7521], 'PLG' => [-2.9761, 104.7754]][$branch->code] ?? [-2.5, 118.0];
        $fleets = Fleet::query()->where('branch_id', $branch->id)->where('status', '!=', 'nonaktif')->limit(60)->get();
        $drivers = Driver::query()->where('branch_id', $branch->id)->whereNotNull('syop_driver_id')->limit(70)->get();
        if ($fleets->isEmpty() || $drivers->isEmpty()) {
            $this->warn('  tidak ada armada/driver — dilewati');

            return [];
        }

        // Geofence
        $spots = [['Pool '.$branch->name, 'pool', 0, 0], ['Depot '.$branch->name, 'depot', 0.012, -0.01], ['Terminal BBM', 'terminal', -0.01, 0.014], ['Site A (tambang)', 'customer', 0.09, 0.05],
            ['Site B (tambang)', 'customer', -0.07, 0.08], ['Site C (industri)', 'customer', 0.05, -0.07], ['Site D (perkebunan)', 'customer', -0.06, -0.06], ['Site E (marine)', 'customer', 0.1, -0.02], ['Rest area KM 32', 'rest_area', 0.045, 0.03]];
        $geo = [];
        foreach ($spots as [$name, $type, $dLat, $dLng]) {
            $geo[$name] = Geofence::query()->create(['branch_id' => $branch->id, 'name' => $name, 'type' => $type, 'latitude' => $lat0 + $dLat, 'longitude' => $lng0 + $dLng, 'radius_m' => 350]);
        }
        $customerSpots = array_values(array_filter($geo, fn ($g) => $g->type === 'customer'));

        // Perangkat
        foreach ($fleets as $i => $f) {
            if ($i % 11 === 10) {
                continue; // sebagian unit belum terpasang alat
            }
            TelematicsDevice::query()->create(['vendor' => 'generic', 'device_id' => 'SIM-'.$branch->code.'-'.$f->id, 'plate' => $f->plate_number, 'fleet_id' => $f->id,
                'last_seen_at' => now()->subMinutes($i % 23 === 22 ? 120 : (($i % 17 === 16) ? 41 : mt_rand(0, 4))), 'installed_at' => now()->subWeeks(6)]);
        }

        // Risiko per driver (sebagian kecil sangat berisiko, sebagian bersih)
        $risk = [];
        foreach ($drivers->values() as $i => $d) {
            $risk[$d->syop_driver_id] = $i < 5 ? 3.0 : ($i < 25 ? 0.0 : (mt_rand(0, 100) / 100) * 1.2);
        }
        $wasteful = $fleets->shuffle()->take(4)->pluck('id')->all();
        $idleHeavy = $fleets->shuffle()->take(2)->pluck('id')->all();

        // Rute baku per customer: jarak baku berbeda-beda; sebagian kecil trip sengaja menyimpang (+30–60%).
        $stdKm = [];
        $routeIds = [];
        foreach ($customers as $ci => $cname) {
            $stdKm[$ci] = 110 + $ci * 30;
            $routeIds[$ci] = Route::query()->updateOrCreate(
                ['origin_key' => RouteService::key("Terminal {$branch->code}"), 'destination_key' => RouteService::key($cname)],
                ['branch_id' => $branch->id, 'name' => "Terminal {$branch->code} → {$cname}", 'origin' => "Terminal {$branch->code}", 'destination' => $cname, 'std_km' => $stdKm[$ci], 'tolerance_pct' => 25, 'baseline_kml' => round(app(SettingsService::class)->baselineKml(16) * 1.02, 2)],
            )->id;
        }

        $tripIds = [];
        $perDay = max(3, (int) round($fleets->count() * 0.8)); // ±1 trip per unit per hari kerja
        for ($day = $weeks * 7; $day >= 1; $day--) {
            $date = now()->subDays($day)->startOfDay();
            if ($date->isSunday()) {
                continue;
            }
            foreach ($fleets->shuffle()->take($perDay) as $f) {
                $driver = $drivers->random();
                $ci = array_rand($customers);
                $night = mt_rand(0, 100) < 18;
                $start = $date->copy()->setTime($night ? 22 : mt_rand(5, 10), mt_rand(0, 59));
                $cap = (int) ($f->capacity ?: 16);
                $muat = $cap * 1000;
                $bad = $ci === 1; // Customer SIM-B: antrean bongkar buruk
                $layHours = $bad ? mt_rand(40, 80) / 10 : mt_rand(10, 35) / 10;
                $tTerm = $start->copy()->addMinutes(mt_rand(50, 80));
                $tLoaded = $tTerm->copy()->addMinutes(mt_rand(35, 70));
                $tCust = $tLoaded->copy()->addMinutes(mt_rand(120, 200));
                $tDone = $tCust->copy()->addMinutes((int) ($layHours * 60));
                $eta = $tCust->copy()->addMinutes($bad ? mt_rand(-45, 100) : (mt_rand(0, 100) < 88 ? mt_rand(-5, 28) : mt_rand(31, 90)));
                $late = $tCust->gt($eta);
                $realisasi = $muat * (1 - (mt_rand(0, 100) < 6 ? mt_rand(8, 20) / 10000 : mt_rand(0, 6) / 10000));
                $id = $this->dsd++;
                $kmTrip = (int) round($stdKm[$ci] * (mt_rand(0, 100) < 5 ? mt_rand(130, 160) / 100 : mt_rand(94, 107) / 100));
                TripFact::query()->create([
                    'origin' => "Terminal {$branch->code}", 'destination' => $customers[$ci], 'route_id' => $routeIds[$ci],
                    'id_dsd' => $id, 'no_spj' => sprintf('SPJ-SIM-%05d', $id - 810000), 'nomor_do' => sprintf('DN/SIM/%05d', $id - 810000), 'customer' => $customers[$ci], 'branch_id' => $branch->id,
                    'syop_driver_id' => $driver->syop_driver_id, 'plate' => $f->plate_number, 'capacity_kl' => $cap, 'started_at' => $start, 'tiba_terminal_at' => $tTerm, 'selesai_muat_at' => $tLoaded,
                    'tiba_customer_at' => $tCust, 'mulai_bongkar_at' => $tCust->copy()->addMinutes(10), 'selesai_at' => $tDone, 'sampai_pool_at' => $tDone->copy()->addMinutes(mt_rand(60, 120)),
                    'signed_at' => $tDone->copy()->addMinutes($bad ? mt_rand(90, 200) : mt_rand(20, 110)), 'eta_at' => $eta, 'delivered_at' => $tCust, 'volume_muat_l' => $muat, 'volume_realisasi_l' => $realisasi,
                    'late_loading' => mt_rand(0, 100) < 8, 'late_arrival' => $late, 'km' => $kmTrip,
                ]);
                $trip = TripFact::query()->where('id_dsd', $id)->first();
                $tripIds[] = $id;

                DriverTripScore::query()->create([
                    'id_dsd' => $id, 'no_spj' => $trip->no_spj, 'nomor_do' => $trip->nomor_do, 'customer' => $trip->customer, 'syop_driver_id' => $driver->syop_driver_id, 'driver_name' => $driver->name,
                    'branch_id' => $branch->id, 'plate' => $f->plate_number, 'period' => $start->format('Y-m'), 'started_at' => $start, 'km' => $trip->km, 'ping_count' => 120,
                    'metrics' => ['sop' => ['p2h_berangkat' => mt_rand(0, 100) > 2, 'p2h_pulang' => mt_rand(0, 100) > 4, 'foto_bongkaran' => true, 'tanda_tangan' => true, 'realisasi_volume' => true], 'covered' => ['behavior' => true], 'final' => true],
                ]);

                $factor = in_array($f->id, $wasteful, true) ? 0.76 : mt_rand(92, 108) / 100;
                TripTelematics::query()->updateOrCreate(['plate' => $f->plate_number, 'started_at' => $start], ['id_dsd' => $id, 'ended_at' => $tDone, 'distance_km' => $trip->km, 'fuel_liters' => round($trip->km / (app(SettingsService::class)->baselineKml($cap) * $factor), 1),
                    'idle_minutes' => in_array($f->id, $idleHeavy, true) ? mt_rand(220, 320) : mt_rand(15, 90), 'max_speed_kmh' => mt_rand(60, 95)]);

                // Event perangkat lewat jalur ingest yang sama dengan hardware asli
                $r = $risk[$driver->syop_driver_id] ?? 0;
                $codes = [];
                foreach ([['harsh_braking', 0.5], ['dms_distraction', 0.7], ['overspeed', 0.4], ['adas_forward_collision', 0.2], [$night ? 'dms_fatigue_l2' : 'dms_fatigue_l1', $night ? 0.7 : 0.15]] as [$code, $p]) {
                    if (mt_rand(0, 1000) / 1000 < $p * $r * 0.6) {
                        $codes[] = $code;
                    }
                }
                foreach ($codes as $k => $code) {
                    $ingest->handleBatch('generic', [['kind' => 'event', 'id' => "sim-{$id}-{$k}", 'plate' => $f->plate_number, 'driver_id' => $driver->syop_driver_id, 'code' => $code,
                        'time' => $start->copy()->addMinutes(mt_rand(30, 330))->toIso8601String(), 'lat' => $lat0 + mt_rand(-50, 50) / 1000, 'lng' => $lng0 + mt_rand(-50, 50) / 1000, 'speed' => mt_rand(55, 100)]]);
                }
            }
        }

        // Event lama: hasil review (Valid sebagian besar, sebagian False alarm); 2 hari terakhir masih menunggu review
        DriverScoreEvent::query()->where('branch_id', $branch->id)->where('external_id', 'like', 'generic:sim-%')->where('occurred_at', '<', now()->subDays(2))
            ->update(['review_status' => 'VALID', 'review_note' => 'Simulasi: hasil review', 'reviewed_at' => now()]);
        DriverScoreEvent::query()->where('branch_id', $branch->id)->where('external_id', 'like', 'generic:sim-%')->where('occurred_at', '<', now()->subDays(2))->inRandomOrder()->limit(25)
            ->update(['review_status' => 'FALSE_ALARM', 'review_note' => 'Simulasi: false alarm']);
        // Alert lama sudah ditutup dengan waktu respon realistis
        foreach (Alert::query()->where('source', 'vendor')->where('branch_id', $branch->id)->where('occurred_at', '<', now()->subDay())->where('status', '!=', 'CLOSED')->get() as $a) {
            $resp = $a->severity === 'critical' ? mt_rand(45, 170) : mt_rand(120, 900);
            $a->update(['status' => 'CLOSED', 'response_seconds' => $resp, 'acknowledged_at' => $a->occurred_at->copy()->addSeconds($resp), 'closed_at' => $a->occurred_at->copy()->addMinutes(30), 'resolution' => 'Simulasi: ditangani operator']);
        }

        // Kondisi unit SAAT INI per fase
        $this->currentStates($branch, $fleets, $geo, $customerSpots, $customers, $drivers, $lat0, $lng0, $ingest, $alerts);

        // Keuangan, maintenance, komplain, coaching, shift
        $this->finance($fleets);
        $this->maintenance($fleets, $branch);
        $this->complaints($branch, $customers, $tripIds);
        $this->shifts($branch);

        return $tripIds;
    }

    /** @param Collection<int, Fleet> $fleets @param array<string, Geofence> $geo @param array<int, Geofence> $cs @param array<int, string> $customers @param \Illuminate\Support\Collection<int, Driver> $drivers */
    private function currentStates(Branch $branch, $fleets, array $geo, array $cs, array $customers, $drivers, float $lat0, float $lng0, TelematicsIngestService $ingest, AlertService $alerts): void
    {
        $phases = ['jalan' => 0.44, 'loading' => 0.09, 'bongkar' => 0.11, 'idle' => 0.13, 'standby' => 0.16];
        $units = $fleets->values();
        $cursor = 0;
        foreach ($phases as $phase => $share) {
            $count = (int) round($units->count() * $share);
            foreach ($units->slice($cursor, $count) as $f) {
                $cursor++;
                $g = match ($phase) {
                    'loading' => $geo['Terminal BBM'], 'bongkar' => $cs[array_rand($cs)], 'standby' => $geo['Pool '.$branch->name], default => null,
                };
                $lat = $g ? (float) $g->latitude + mt_rand(-20, 20) / 10000 : $lat0 + mt_rand(-700, 700) / 10000;
                $lng = $g ? (float) $g->longitude + mt_rand(-20, 20) / 10000 : $lng0 + mt_rand(-700, 700) / 10000;
                VehicleState::query()->updateOrCreate(['plate' => $f->plate_number], [
                    'branch_id' => $branch->id, 'last_position_at' => now()->subSeconds(mt_rand(5, 120)), 'latitude' => $lat, 'longitude' => $lng,
                    'speed_kmh' => $phase === 'jalan' ? mt_rand(40, 78) : 0, 'ignition' => $phase !== 'standby', 'geofence_id' => $g?->id, 'fuel_level_liters' => mt_rand(80, 280),
                    'idle_since' => $phase === 'idle' ? now()->subMinutes(mt_rand(20, 90)) : null, 'stopped_since' => in_array($phase, ['loading', 'bongkar', 'idle', 'standby'], true) ? now()->subMinutes(mt_rand(5, 60)) : null,
                ]);
                if (in_array($phase, ['jalan', 'loading', 'bongkar'], true)) {
                    $this->activeTrip($branch, $f, $drivers->random(), $phase, $customers[array_rand($customers)]);
                }
            }
        }

        // Alert terbuka SAAT INI lewat jalur ingest asli (DMS, BBM, stop, tanpa login) + kasus sistem
        $active = TripFact::query()->where('branch_id', $branch->id)->whereNull('sampai_pool_at')->where('id_dsd', '>=', 820000)->get();
        $pick = fn (int $i) => $active->values()->get($i);
        $t = now();
        $ev = [];
        if ($a = $pick(0)) {
            $ev[] = ['kind' => 'event', 'id' => 'sim-now-fatigue-'.$branch->code, 'plate' => $a->plate, 'driver_id' => $a->syop_driver_id, 'code' => 'dms_fatigue_l2', 'time' => $t->copy()->subMinutes(4)->toIso8601String(), 'lat' => $lat0 + 0.03, 'lng' => $lng0 + 0.02, 'speed' => 64, 'video_url' => 'https://contoh.vendor/klip/mengantuk-12s.mp4'];
        }
        if ($a = $pick(1)) {
            $ev[] = ['kind' => 'event', 'id' => 'sim-now-phone-'.$branch->code, 'plate' => $a->plate, 'driver_id' => $a->syop_driver_id, 'code' => 'dms_phone', 'time' => $t->copy()->subMinutes(9)->toIso8601String(), 'lat' => $lat0 - 0.02, 'lng' => $lng0 + 0.04, 'speed' => 52];
        }
        if ($a = $pick(2)) {
            $ev[] = ['kind' => 'event', 'id' => 'sim-now-manhole-'.$branch->code, 'plate' => $a->plate, 'driver_id' => $a->syop_driver_id, 'code' => 'manhole_open', 'time' => $t->copy()->subMinutes(15)->toIso8601String(), 'lat' => $lat0 + 0.2, 'lng' => $lng0 + 0.2];
        }
        $ingest->handleBatch('generic', $ev);
        if ($a = $pick(3)) {
            $ingest->handleBatch('generic', [
                ['kind' => 'fuel', 'id' => 'sim-f1-'.$branch->code, 'plate' => $a->plate, 'time' => $t->copy()->subMinutes(9)->toIso8601String(), 'level_liters' => 190],
                ['kind' => 'fuel', 'id' => 'sim-f2-'.$branch->code, 'plate' => $a->plate, 'time' => $t->copy()->subMinutes(3)->toIso8601String(), 'level_liters' => 70],
            ]);
            VehicleState::query()->where('plate', $a->plate)->update(['latitude' => $lat0 + 0.12, 'longitude' => $lng0 + 0.09, 'geofence_id' => null]);
            $ingest->handleBatch('generic', [['kind' => 'fuel', 'id' => 'sim-f3-'.$branch->code, 'plate' => $a->plate, 'time' => $t->copy()->subMinute()->toIso8601String(), 'level_liters' => 40]]);
        }
        if ($a = $pick(4)) {
            $alerts->raise(['type' => 'unscheduled_stop', 'severity' => 'high', 'title' => 'Stop tidak terjadwal 22 menit', 'plate' => $a->plate, 'branch_id' => $branch->id, 'syop_driver_id' => $a->syop_driver_id,
                'driver_name' => Driver::where('syop_driver_id', $a->syop_driver_id)->value('name'), 'id_dsd' => $a->id_dsd, 'latitude' => $lat0 + 0.07, 'longitude' => $lng0 - 0.04, 'occurred_at' => $t->copy()->subMinutes(22), 'dedupe_key' => 'sim-stop-'.$branch->code, 'source' => 'vendor']);
        }
        if ($a = $pick(5)) {
            $alerts->raise(['type' => 'eta_late', 'severity' => 'high', 'title' => 'ETA terlambat 75 menit', 'plate' => $a->plate, 'branch_id' => $branch->id, 'id_dsd' => $a->id_dsd, 'occurred_at' => $t->copy()->subMinutes(40), 'dedupe_key' => 'sim-eta-'.$branch->code, 'detail' => ['no_spj' => $a->no_spj, 'customer' => $a->customer]]);
        }
        $svc = $units->last();
        $alerts->raise(['type' => 'service_overdue', 'severity' => 'medium', 'title' => 'Jadwal servis terlewat 1.200 km', 'plate' => $svc->plate_number, 'branch_id' => $branch->id, 'occurred_at' => $t->copy()->subHours(3), 'dedupe_key' => 'sim-svc-'.$branch->code]);
        // Alert kritis hari ini yang sudah >30 menit: sudah diakui operator (waktu respon ±2 menit), sisakan yang segar.
        foreach (Alert::query()->where('branch_id', $branch->id)->where('severity', 'critical')->where('status', 'NEW')->where('occurred_at', '>=', now()->startOfDay())->where('occurred_at', '<', now()->subMinutes(30))->get() as $a) {
            $resp = mt_rand(70, 150);
            $a->update(['status' => 'CLOSED', 'response_seconds' => $resp, 'acknowledged_at' => $a->occurred_at->copy()->addSeconds($resp), 'closed_at' => $a->occurred_at->copy()->addMinutes(20), 'resolution' => 'Simulasi: driver dihubungi, kondisi aman']);
        }
        $this->call('monitoring:evaluate'); // perangkat offline dll.
    }

    private function activeTrip(Branch $branch, Fleet $f, Driver $d, string $phase, string $customer): void
    {
        $start = now()->subMinutes(mt_rand(90, 400));
        $cap = (int) ($f->capacity ?: 16);
        $id = 820000 + (int) $f->id;
        TripFact::query()->updateOrCreate(['id_dsd' => $id], [
            'no_spj' => 'SPJ-SIM-A'.$f->id, 'nomor_do' => 'DN/SIM/A'.$f->id, 'customer' => $customer, 'branch_id' => $branch->id, 'syop_driver_id' => $d->syop_driver_id, 'plate' => $f->plate_number, 'capacity_kl' => $cap,
            'started_at' => $start, 'tiba_terminal_at' => $phase === 'loading' ? now()->subMinutes(30) : $start->copy()->addMinutes(55), 'selesai_muat_at' => $phase === 'loading' ? null : $start->copy()->addMinutes(120),
            'tiba_customer_at' => $phase === 'bongkar' ? now()->subMinutes(mt_rand(10, 260)) : null, 'eta_at' => now()->addMinutes(mt_rand(-80, 120)), 'volume_muat_l' => $cap * 1000, 'km' => 0,
        ]);
    }

    /** @param Collection<int, Fleet> $fleets */
    private function finance($fleets): void
    {
        $costType = CostType::query()->first();
        foreach ($fleets as $i => $f) {
            foreach ([now()->format('Y-m')] as $period) {
                $rev = ($i % 29 === 28 || $i % 31 === 30) ? mt_rand(85, 95) : mt_rand(150, 190);
                $r = FleetRevenue::query()->create(['fleet_id' => $f->id, 'period' => $period, 'source_po_number' => 'SIM-'.$f->id, 'amount' => $rev * 1_000_000, 'synced_at' => now()]);
                $this->ids['revenues'][] = $r->id;
                $c = OperationalCost::query()->create(['fleet_id' => $f->id, 'cost_type_id' => $costType->id, 'amount' => mt_rand(105, 128) * 1_000_000, 'source_type' => 'manual', 'source_id' => 999001, 'incurred_at' => now()->startOfMonth()->addDays(mt_rand(0, 2))]);
                $this->ids['costs'][] = $c->id;
            }
        }
    }

    /** @param Collection<int, Fleet> $fleets */
    private function maintenance($fleets, Branch $branch): void
    {
        $user = User::query()->where('branch_id', $branch->id)->first() ?? User::query()->first();
        foreach ($fleets->shuffle()->take(max(2, (int) round($fleets->count() * 0.07))) as $f) {
            $this->ids['downtimes'][] = FleetDowntime::query()->create(['fleet_id' => $f->id, 'started_at' => now()->subDays(mt_rand(1, 3))])->id;
        }
        foreach ($fleets->shuffle()->take(6) as $f) {
            $this->ids['downtimes'][] = FleetDowntime::query()->create(['fleet_id' => $f->id, 'started_at' => now()->subDays(mt_rand(10, 25)), 'ended_at' => now()->subDays(mt_rand(5, 9))])->id;
        }
        $diag = ['ban depan aus', 'kampas rem habis', 'aki lemah & kabel longgar', 'pompa tidak maksimal', 'ban belakang bocor', 'rem blong', 'suspensi patah per', 'ban pecah', 'lampu mati', 'valve bocor'];
        foreach ($diag as $i => $text) {
            $this->ids['requests'][] = MaintenanceRequest::query()->create(['request_no' => sprintf('SIM-%s-%03d', $branch->code, $i), 'type' => 'perbaikan', 'priority' => 'medium', 'fleet_id' => $fleets->random()->id,
                'requested_by' => $user->id, 'description' => $text, 'diagnosis' => $text, 'status' => 'submitted'])->id;
        }
    }

    /** @param array<int, string> $customers @param array<int, int> $tripIds */
    private function complaints(Branch $branch, array $customers, array $tripIds): void
    {
        $types = ['keterlambatan', 'keterlambatan', 'keterlambatan', 'selisih_volume', 'dokumen_pod', 'perilaku_driver'];
        $recent = TripFact::query()->where('branch_id', $branch->id)->where('started_at', '>=', now()->startOfMonth())->limit(60)->get();
        foreach (range(1, 9) as $i) {
            $trip = $recent->isEmpty() ? null : $recent->random();
            CustomerComplaint::query()->create(['branch_id' => $branch->id, 'customer' => $i <= 5 ? $customers[1] : ($trip->customer ?? $customers[0]), 'type' => $types[array_rand($types)], 'no_spj' => $trip?->no_spj,
                'id_dsd' => $trip?->id_dsd, 'syop_driver_id' => $trip?->syop_driver_id, 'reported_at' => now()->subDays(mt_rand(0, 12)), 'status' => $i % 3 === 0 ? 'closed' : 'open', 'description' => 'Simulasi']);
        }
        $worst = DriverTripScore::query()->where('branch_id', $branch->id)->distinct()->pluck('driver_name', 'syop_driver_id')->take(2);
        foreach ($worst as $sid => $name) {
            DriverCoaching::query()->create(['syop_driver_id' => $sid, 'driver_name' => $name, 'branch_id' => $branch->id, 'period' => now()->format('Y-m'), 'reason' => 'Simulasi: skor safety di bawah target', 'due_date' => $sid % 2 ? now()->addDays(10) : now()->subDays(3), 'status' => $sid % 2 ? 'OPEN' : 'OVERDUE']);
        }
    }

    private function shifts(Branch $branch): void
    {
        $users = User::query()->where('branch_id', $branch->id)->limit(4)->get();
        foreach ([['Shift 1', '06:00', '14:00'], ['Shift 2', '14:00', '22:00'], ['Shift 3', '22:00', '06:00']] as [$name, $s, $e]) {
            $shift = MonitoringShift::query()->create(['branch_id' => $branch->id, 'name' => $name, 'start_time' => $s, 'end_time' => $e]);
            foreach ($users->take(2) as $u) {
                ShiftAssignment::query()->firstOrCreate(['shift_id' => $shift->id, 'user_id' => $u->id, 'date' => today()]);
            }
        }
    }

    private function purge(SettingsService $settings): int
    {
        if (! $settings->get('simulation')) {
            $this->error('Tidak ada data simulasi yang tercatat (pengaturan simulation=false) — dibatalkan agar data nyata tidak terhapus.');

            return self::FAILURE;
        }
        $ids = DashboardSetting::query()->where('key', 'simulation_ids')->value('value') ?? [];
        DB::transaction(function () use ($ids) {
            foreach (['alerts', 'trip_facts', 'trip_telematics', 'fuel_readings', 'vehicle_positions', 'vehicle_states', 'driver_unit_sessions', 'telematics_devices', 'telematics_raw_events', 'customer_complaints', 'driver_coachings', 'shift_assignments', 'monitoring_shifts', 'geofences', 'customer_profiles'] as $t) {
                DB::table($t)->delete();
            }
            Route::query()->where('destination', 'like', 'Customer SIM-%')->delete(); // hanya rute simulasi; rute buatan pengguna aman
            DriverScoreEvent::query()->where('external_id', 'like', 'generic:sim-%')->delete();
            DriverTripScore::query()->where('id_dsd', '>=', 810000)->delete();
            DriverMonthlyScore::query()->delete(); // turunan — dihitung ulang oleh driver-scoring:sync
            FleetRevenue::query()->where(fn ($q) => $q->whereIn('id', $ids['revenues'] ?? [])->orWhere('source_po_number', 'like', 'SIM-%'))->delete();
            OperationalCost::query()->where(fn ($q) => $q->whereIn('id', $ids['costs'] ?? [])->orWhere(fn ($w) => $w->where('source_type', 'manual')->where('source_id', 999001)))->delete();
            FleetDowntime::query()->whereIn('id', $ids['downtimes'] ?? [])->delete();
            MaintenanceRequest::query()->where(fn ($q) => $q->whereIn('id', $ids['requests'] ?? [])->orWhere('request_no', 'like', 'SIM-%'))->delete();
            DashboardSetting::query()->whereIn('key', ['simulation', 'simulation_ids', 'markers'])->delete();
        });
        $this->info('Data simulasi dibersihkan. Jalankan `php artisan driver-scoring:sync` untuk menghitung ulang skor nyata.');

        return self::SUCCESS;
    }
}
