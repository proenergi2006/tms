<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\DriverScoring\Models\DriverScoreEvent;
use App\Modules\DriverScoring\Models\DriverTripScore;
use App\Modules\DriverScoring\Services\DriverScoringService;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Fleet\Models\FleetDowntime;
use App\Modules\Fleet\Models\FleetRevenue;
use App\Modules\Fleet\Models\FuelLog;
use App\Modules\Fleet\Models\OperationalCost;
use App\Modules\Fleet\Services\FleetReliabilityService;
use App\Modules\FleetMonitoring\Services\FleetMonitoringService;
use App\Modules\Maintenance\Models\Request as MaintenanceRequest;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\Monitoring\Models\Alert;
use App\Modules\Monitoring\Models\CustomerComplaint;
use App\Modules\Monitoring\Models\CustomerProfile;
use App\Modules\Monitoring\Models\DriverCoaching;
use App\Modules\Monitoring\Models\Geofence;
use App\Modules\Monitoring\Models\MonitoringShift;
use App\Modules\Monitoring\Models\ShiftAssignment;
use App\Modules\Monitoring\Models\TelematicsDevice;
use App\Modules\Monitoring\Models\TripFact;
use App\Modules\Monitoring\Models\TripTelematics;
use App\Modules\Monitoring\Models\VehiclePosition;
use App\Modules\Monitoring\Models\VehicleState;
use App\Modules\Shipment\Services\ShipmentService;
use App\Modules\SyopIntegration\Contracts\SyopDataProviderInterface;
use App\Support\OspodTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Empat dashboard Logistik Cabang: Monitoring Center, Driver Safety, Fleet,
 * Customer Experience. Role cabang selalu dikunci ke cabangnya; role global
 * boleh memilih cabang atau melihat semua. Semua angka dihitung dari data
 * nyata (POD/TMS/perangkat); bila sumbernya belum ada, nilainya null —
 * BUKAN dikarang — dan layar menampilkan "belum ada data".
 */
class DashboardService
{
    private const SEVERITY_RANK = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly FleetMonitoringService $positions,
        private readonly ShipmentService $shipments,
        private readonly FleetReliabilityService $reliability,
        private readonly DriverScoringService $scoring,
        private readonly McEasyDashboardService $mceasy,
    ) {}

    public function branchFor(User $user, ?int $requested): ?int
    {
        return $user->isBranchScoped() ? $user->branch_id : $requested;
    }

    // ───────────────────────── Customer Experience ─────────────────────────

    /**
     * Rata-rata hari dari POD terkirim sampai invoice terbit (SYOP: pro_invoice_admin_detail.id_dsd).
     * Null bila belum ada trip yang sudah ditagih / SYOP tidak terjangkau — tidak mengarang angka.
     */
    private function podToInvoiceDays(Collection $trips): ?float
    {
        $done = $trips->filter(fn ($t) => $t->delivered_at ?? $t->selesai_at);
        if ($done->isEmpty()) {
            return null;
        }

        try {
            $invoices = app(SyopDataProviderInterface::class)->getInvoiceByDsd($done->pluck('id_dsd')->all());
        } catch (Throwable) {
            return null;
        }

        $days = $done->map(function ($t) use ($invoices) {
            $inv = $invoices[(int) $t->id_dsd] ?? null;
            if (! $inv) {
                return null;
            }

            return max(0, Carbon::parse($t->delivered_at ?? $t->selesai_at)->startOfDay()->diffInDays(Carbon::parse($inv['tgl_invoice'])->startOfDay(), false));
        })->filter(fn ($d) => $d !== null);

        return $days->isEmpty() ? null : round($days->avg(), 1);
    }

    /** @return array<string, mixed> */
    public function customer(?int $branchId, string $period): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfDay();
        $end = $start->copy()->endOfMonth();
        $tg = $this->settings->get('targets');
        $trips = $this->completedTrips($branchId, $start, $end);

        $profiles = CustomerProfile::query()->get()->keyBy('customer_name');
        $complaints = CustomerComplaint::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereBetween('reported_at', [$start, $end])->get();

        $rows = $trips->groupBy(fn ($t) => $t->customer ?? '-')->map(function (Collection $g, string $customer) use ($profiles, $complaints, $tg) {
            $m = $this->tripMetrics($g, $tg);

            return [
                'customer' => $customer, 'segment' => $profiles[$customer]->segment ?? null, 'trips' => $g->count(),
                'volume_kl' => round($g->sum(fn ($t) => (float) ($t->volume_realisasi_l ?? $t->volume_muat_l ?? 0)) / 1000, 1),
                'complaints' => $complaints->where('customer', $customer)->count(),
            ] + $m;
        })->sortByDesc('volume_kl')->values();

        $all = $this->tripMetrics($trips, $tg);
        $tripCount = $trips->count();

        $weekly = collect(range(7, 0))->map(function ($i) use ($branchId, $tg) {
            $ws = now()->subWeeks($i)->startOfWeek();
            $wt = $this->completedTrips($branchId, $ws, $ws->copy()->endOfWeek());

            return ['week' => $ws->format('d M'), 'eta_accuracy_pct' => $this->tripMetrics($wt, $tg)['eta_accuracy_pct'], 'trips' => $wt->count()];
        })->values();

        $insights = [];
        if ($rows->isNotEmpty()) {
            $worst = $rows->sortByDesc('complaints')->first();
            if ($worst['complaints'] > 0) {
                $insights[] = "{$worst['customer']} memberi komplain terbanyak ({$worst['complaints']})".($worst['laytime_hours'] ? " dan laytime {$worst['laytime_hours']} jam" : '').'.';
            }
            $slow = $rows->filter(fn ($r) => $r['laytime_hours'] !== null)->sortByDesc('laytime_hours')->first();
            if ($slow && $slow['laytime_hours'] > $tg['laytime_limit_hours']) {
                $insights[] = "Laytime {$slow['customer']} {$slow['laytime_hours']} jam melewati batas {$tg['laytime_limit_hours']} jam — bahas jadwal slot bongkar.";
            }
        }

        return [
            'period' => $period, 'targets' => $tg, 'simulation' => (bool) $this->settings->get('simulation'),
            'kpis' => [
                'eta_accuracy_pct' => $all['eta_accuracy_pct'], 'epod_hours' => $all['epod_hours'], 'otif_pct' => $all['otif_pct'],
                'pod_to_invoice_days' => $this->podToInvoiceDays($trips),
                'complaints_per_100' => $tripCount > 0 ? round($complaints->count() / $tripCount * 100, 1) : null,
                'complaints' => $complaints->count(), 'trips' => $tripCount, 'customers' => $rows->count(),
            ],
            'rows' => $rows, 'weekly_eta' => $weekly,
            'complaint_types' => $complaints->groupBy('type')->map->count()->sortDesc(),
            'insights' => $insights,
        ];
    }

    /** @return Collection<int, TripFact> */
    private function completedTrips(?int $branchId, Carbon $start, Carbon $end): Collection
    {
        return TripFact::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereBetween('started_at', [$start, $end])->where(fn ($q) => $q->whereNotNull('selesai_at')->orWhereNotNull('sampai_pool_at'))->get();
    }

    /** @param Collection<int, TripFact> $g @param array<string, mixed> $tg @return array<string, mixed> */
    private function tripMetrics(Collection $g, array $tg): array
    {
        $onTimeEval = $g->filter(fn ($t) => $t->late_arrival !== null);
        $inFullEval = $g->filter(fn ($t) => $t->volume_muat_l > 0 && $t->volume_realisasi_l !== null);
        $otifEval = $g->filter(fn ($t) => $t->late_arrival !== null && $t->volume_muat_l > 0 && $t->volume_realisasi_l !== null);
        $inFull = fn ($t) => abs((float) $t->volume_muat_l - (float) $t->volume_realisasi_l) / (float) $t->volume_muat_l * 100 <= $tg['in_full_tolerance_pct'];
        $etaEval = $g->filter(fn ($t) => $t->eta_at && $t->delivered_at);
        $lay = $g->filter(fn ($t) => $t->tiba_customer_at && $t->selesai_at)->map(fn ($t) => $t->tiba_customer_at->diffInMinutes($t->selesai_at) / 60);
        $epod = $g->filter(fn ($t) => $t->selesai_at && $t->signed_at)->map(fn ($t) => $t->selesai_at->diffInMinutes($t->signed_at) / 60);
        $muat = (float) $inFullEval->sum('volume_muat_l');
        $loss = (float) $inFullEval->sum(fn ($t) => max(0, (float) $t->volume_muat_l - (float) $t->volume_realisasi_l));

        return [
            'otif_pct' => $otifEval->isEmpty() ? null : round($otifEval->filter(fn ($t) => ! $t->late_arrival && $inFull($t))->count() / $otifEval->count() * 100),
            'on_time_pct' => $onTimeEval->isEmpty() ? null : round($onTimeEval->filter(fn ($t) => ! $t->late_arrival)->count() / $onTimeEval->count() * 100),
            'losses_pct' => $muat > 0 ? round($loss / $muat * 100, 2) : null,
            'laytime_hours' => $lay->isEmpty() ? null : round($lay->avg(), 1),
            'eta_accuracy_pct' => $etaEval->isEmpty() ? null : round($etaEval->filter(fn ($t) => abs($t->eta_at->diffInMinutes($t->delivered_at)) <= $tg['eta_tolerance_minutes'])->count() / $etaEval->count() * 100),
            'epod_hours' => $epod->isEmpty() ? null : round($epod->avg(), 1),
        ];
    }

    // ───────────────────────────── Fleet ─────────────────────────────

    /** @return array<string, mixed> */
    public function fleet(?int $branchId, string $period): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfDay();
        $end = $start->copy()->endOfMonth();
        $tg = $this->settings->get('targets');
        $daysInPeriod = max(1, (int) ($start->diffInDays(min($end, now()->endOfDay())) + 1));

        $fleets = Fleet::query()->with(['branch:id,name', 'downtimes'])->where('status', '!=', 'nonaktif')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();
        $plates = $fleets->pluck('plate_number');

        // Utilisasi: hari ada trip POD atau bergerak (GPS alat) ÷ hari tersedia (tidak sedang downtime)
        $tripDays = TripFact::query()->whereIn('plate', $plates)->whereBetween('started_at', [$start, $end])->get(['plate', 'started_at'])
            ->groupBy('plate')->map(fn ($g) => $g->map(fn ($t) => $t->started_at->toDateString())->unique());
        $moveDays = VehiclePosition::query()->whereIn('plate', $plates)->whereBetween('recorded_at', [$start, $end])->where('speed_kmh', '>', 5)
            ->get(['plate', 'recorded_at'])->groupBy('plate')->map(fn ($g) => $g->map(fn ($p) => $p->recorded_at->toDateString())->unique());

        $util = $fleets->map(function (Fleet $f) use ($tripDays, $moveDays, $start, $end, $daysInPeriod) {
            $down = $f->downtimes->sum(fn (FleetDowntime $d) => max(0, $d->started_at->max($start)->diffInDays(($d->ended_at ?? now())->min($end))));
            $available = max(1, $daysInPeriod - $down);
            $days = collect($tripDays[$f->plate_number] ?? [])->merge($moveDays[$f->plate_number] ?? [])->unique()->count();

            return ['fleet' => $f, 'operating' => min($days, $available), 'available' => $available];
        });
        $byBranch = $util->groupBy(fn ($u) => $u['fleet']->branch?->name ?? '-')->map(fn ($g, $name) => [
            'branch' => $name, 'units' => $g->count(),
            'utilization_pct' => round($g->sum('operating') / max(1, $g->sum('available')) * 100),
        ])->values();

        $rel = $fleets->map(fn (Fleet $f) => $this->reliability->compute($f, $f->downtimes));
        $uptime = $rel->sum('uptime_minutes');
        $period_ = $rel->sum('period_minutes');
        $repairs = $rel->sum('completed_repair_count');

        // Konsumsi BBM: telematika (jarak & liter) → fallback log BBM manual (selisih odometer)
        $tele = TripTelematics::query()->whereIn('plate', $plates)->whereBetween('started_at', [$start, $end])->whereNotNull('fuel_liters')->where('fuel_liters', '>', 0)->get()->groupBy('plate');
        $routeBaselines = app(RouteService::class)->unitBaselines($plates, $start, $end);
        $units = $fleets->map(function (Fleet $f) use ($tele, $start, $end, $routeBaselines) {
            $km = 0.0;
            $liters = 0.0;
            $source = null;
            if (isset($tele[$f->plate_number])) {
                $km = (float) $tele[$f->plate_number]->sum('distance_km');
                $liters = (float) $tele[$f->plate_number]->sum('fuel_liters');
                $source = 'alat';
            } else {
                $logs = FuelLog::query()->where('fleet_id', $f->id)->whereBetween('log_date', [$start, $end])->whereNotNull('odometer')->orderBy('odometer')->get();
                if ($logs->count() >= 2) {
                    $km = (float) ($logs->last()->odometer - $logs->first()->odometer);
                    $liters = (float) $logs->skip(1)->sum('liters');
                    $source = 'log_bbm';
                }
            }
            if ($liters <= 0 || $km <= 0) {
                return null;
            }
            $baseline = $routeBaselines[$f->plate_number] ?? $this->settings->baselineKml($f->capacity ? (int) $f->capacity : null);
            $kml = $km / $liters;

            return [
                'plate' => $f->plate_number, 'branch' => $f->branch?->name, 'km' => round($km), 'liters' => round($liters), 'kml' => round($kml, 2), 'baseline' => $baseline,
                'over_pct' => round(($baseline - $kml) / $baseline * 100, 1), 'source' => $source, 'baseline_source' => isset($routeBaselines[$f->plate_number]) ? 'rute' : 'kapasitas',
            ];
        })->filter()->values();
        $wasteful = $units->filter(fn ($u) => $u['over_pct'] > $tg['fuel_over_pct'])->values();

        $idle = TripTelematics::query()->whereIn('plate', $plates)->whereBetween('started_at', [$start, $end])->whereNotNull('idle_minutes')->get()
            ->groupBy('plate')->map(fn ($g) => $g->sum('idle_minutes') / 60 / $daysInPeriod);
        $idleHeavy = $idle->filter(fn ($h) => $h > $tg['idle_hours_per_day'])->count();

        // PnL per unit
        $revenue = FleetRevenue::query()->whereIn('fleet_id', $fleets->pluck('id'))->where('period', $period)->get()->groupBy('fleet_id')->map->sum('amount');
        $cost = OperationalCost::query()->whereIn('fleet_id', $fleets->pluck('id'))->whereBetween('incurred_at', [$start, $end])->get()->groupBy('fleet_id')->map->sum('amount');
        $pnl = $fleets->filter(fn ($f) => isset($revenue[$f->id]) || isset($cost[$f->id]))->map(fn ($f) => [
            'plate' => $f->plate_number, 'revenue' => (float) ($revenue[$f->id] ?? 0), 'cost' => (float) ($cost[$f->id] ?? 0), 'margin' => (float) (($revenue[$f->id] ?? 0) - ($cost[$f->id] ?? 0)),
        ])->sortByDesc('margin')->values();

        $kmlAll = $units->sum('liters') > 0 ? round($units->sum('km') / $units->sum('liters'), 2) : null;
        $insights = [];
        if ($wasteful->isNotEmpty()) {
            $insights[] = $wasteful->count().' unit lebih boros dari '.$tg['fuel_over_pct'].'% di bawah baseline ('.$wasteful->take(3)->pluck('plate')->implode(', ').') — cek driver/idle/injektor.';
        }
        $weak = $byBranch->sortBy('utilization_pct')->first();
        if ($weak && $weak['utilization_pct'] < $tg['utilization_pct'] && $byBranch->count() > 1) {
            $insights[] = "Utilisasi {$weak['branch']} {$weak['utilization_pct']}% di bawah target {$tg['utilization_pct']}% — pertimbangkan redistribusi unit antar pool.";
        }

        return [
            'period' => $period, 'targets' => $tg, 'simulation' => (bool) $this->settings->get('simulation'),
            'kpis' => [
                'units' => $fleets->count(), 'units_own' => $fleets->where('ownership', '!=', 'sewa')->count(), 'units_rented' => $fleets->where('ownership', 'sewa')->count(),
                'utilization_pct' => $util->sum('available') > 0 ? round($util->sum('operating') / $util->sum('available') * 100) : null,
                'availability_pct' => $period_ > 0 ? round($uptime / $period_ * 100, 1) : null,
                'avg_kml' => $kmlAll, 'wasteful_units' => $wasteful->count(), 'units_with_fuel_data' => $units->count(),
                'mttr_days' => $repairs > 0 ? round($rel->sum('total_repair_minutes') / $repairs / 1440, 1) : null, 'idle_heavy_units' => $idleHeavy,
            ],
            'utilization_by_branch' => $byBranch, 'fuel_units' => $units->sortBy('kml')->values(), 'pnl_top' => $pnl->take(3)->values(), 'pnl_bottom' => $pnl->reverse()->take(2)->values(),
            'pnl_count' => $pnl->count(), 'wo_causes' => $this->woCauses($branchId, $start, $end), 'route_deviation' => $this->routeDeviations($branchId, $start, $end), 'insights' => $insights,
        ];
    }

    /** @return array{trips_on_route: int, count: int, rows: array<int, array<string, mixed>>} Trip yang jaraknya melampaui rute baku + toleransi. */
    private function routeDeviations(?int $branchId, Carbon $start, Carbon $end): array
    {
        $trips = TripFact::query()->with('route')->whereNotNull('route_id')->where('km', '>', 0)->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereBetween('started_at', [$start, $end])->where(fn ($q) => $q->whereNotNull('selesai_at')->orWhereNotNull('sampai_pool_at'))->get();
        $routes = app(RouteService::class);
        $rows = $trips->map(function (TripFact $t) use ($routes) {
            $d = $routes->deviation($t->route, (float) $t->km);

            return $d ? ['no_spj' => $t->no_spj, 'plate' => $t->plate, 'route' => $t->route->name, 'std_km' => $d['std_km'], 'km' => $d['km'], 'deviation_pct' => $d['deviation_pct'], 'date' => $t->started_at->toDateString()] : null;
        })->filter()->sortByDesc('deviation_pct')->values();

        return ['trips_on_route' => $trips->count(), 'count' => $rows->count(), 'rows' => $rows->take(8)->all()];
    }

    /** @return array<int, array{cause: string, count: int}> Dari kategori kerusakan terstruktur; pengajuan lama tanpa kategori dikelompokkan dari kata kunci diagnosis. */
    private function woCauses(?int $branchId, Carbon $start, Carbon $end): array
    {
        $groups = ['Ban' => ['ban', 'velg', 'tire'], 'Rem' => ['rem', 'kampas', 'brake'], 'Kelistrikan' => ['listrik', 'aki', 'lampu', 'kabel', 'starter', 'alternator'],
            'Pompa / valve' => ['pompa', 'valve', 'katup', 'selang'], 'Suspensi' => ['suspensi', 'per ', 'shock', 'bushing'], 'Mesin' => ['mesin', 'oli', 'radiator', 'turbo', 'injektor']];

        $requests = MaintenanceRequest::query()->where('type', 'perbaikan')->where('status', '!=', 'rejected')->whereBetween('created_at', [$start, $end])
            ->when($branchId, fn ($q) => $q->whereHas('fleet', fn ($f) => $f->where('branch_id', $branchId)))->get(['diagnosis', 'description', 'failure_category']);
        $labels = ['ban' => 'Ban', 'rem' => 'Rem', 'kelistrikan' => 'Kelistrikan', 'pompa_valve' => 'Pompa / valve', 'suspensi' => 'Suspensi', 'mesin' => 'Mesin', 'bodi' => 'Bodi', 'lainnya' => 'Lainnya'];
        $count = [];
        foreach ($requests as $r) {
            // Kategori terstruktur (dipilih saat pengajuan) didahulukan; pengajuan lama tanpa kategori memakai tebakan kata kunci.
            $text = mb_strtolower(($r->diagnosis ?? '').' '.($r->description ?? ''));
            $label = $labels[$r->failure_category] ?? 'Lainnya';
            foreach ($r->failure_category ? [] : $groups as $name => $words) {
                foreach ($words as $w) {
                    if (str_contains($text, $w)) {
                        $label = $name;
                        break 2;
                    }
                }
            }
            $count[$label] = ($count[$label] ?? 0) + 1;
        }
        arsort($count);

        return collect($count)->map(fn ($n, $k) => ['cause' => $k, 'count' => $n])->values()->all();
    }

    // ──────────────────────────── Driver Safety ────────────────────────────

    /** @return array<string, mixed> */
    public function safety(?int $branchId, ?string $date): array
    {
        // Default: minggu terakhir yang sudah lengkap (minggu berjalan baru berisi 1–2 hari data).
        $ref = $date ? Carbon::parse($date) : now()->subWeek();
        $ws = $ref->copy()->startOfWeek();
        $cfg = $this->scoring->settingsFor($ws);
        $tg = $this->settings->get('targets');

        $current = $this->weeklyDriverScores($branchId, $ws, $ws->copy()->endOfWeek(), $cfg);
        $previous = $this->weeklyDriverScores($branchId, $ws->copy()->subWeek(), $ws->copy()->subWeek()->endOfWeek(), $cfg)->keyBy('syop_driver_id');
        $ranked = $current->map(fn ($d) => $d + ['delta' => isset($previous[$d['syop_driver_id']]) ? round($d['score'] - $previous[$d['syop_driver_id']]['score'], 1) : null])->sortByDesc('score')->values();

        $weekEvents = $this->safetyEvents($branchId, $ws, $ws->copy()->endOfWeek());
        $fatigue = $weekEvents->filter(fn ($e) => str_starts_with($e->type, 'dms_fatigue'));
        $night = $fatigue->filter(function ($e) {
            $hour = $e->occurred_at->copy()->setTimezone(OspodTime::zone())->hour; // jam malam menurut waktu lokal

            return $hour >= 22 || $hour < 6;
        });

        $trend = collect(range(7, 0))->map(function ($i) use ($branchId, $ws) {
            $s = $ws->copy()->subWeeks($i);
            $e = $s->copy()->endOfWeek();
            $km = (float) TripFact::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereBetween('started_at', [$s, $e])->sum('km');
            $events = $this->safetyEvents($branchId, $s, $e)->count();
            if ($km <= 0 && $events > 0) {
                // Belum ada trip PWA: pakai jarak McEasy untuk plat yang punya event minggu itu.
                $plates = $this->safetyEvents($branchId, $s, $e)->pluck('plate')->filter()->unique()->values()->all();
                $km = array_sum($this->mceasy->distanceByPlate($plates, $s, $e));
            }

            return ['week' => $s->format('d M'), 'week_start' => $s->toDateString(), 'events_per_100km' => $km > 0 ? round($events / $km * 100, 2) : null, 'events' => $events, 'km' => round($km)];
        })->values();

        $trips = DriverTripScore::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereBetween('started_at', [$ws, $ws->copy()->endOfWeek()])->get();
        $p2hOk = $trips->filter(fn ($t) => ($t->metrics['sop']['p2h_berangkat'] ?? false) && ($t->metrics['sop']['p2h_pulang'] ?? false))->count();

        $good = $ranked->filter(fn ($d) => $d['score'] >= $tg['safety_good_score'])->count();
        $prevAvg = $previous->isEmpty() ? null : round($previous->avg('score'), 1);
        $groups = [
            'distraksi' => ['dms_distraction', 'dms_phone', 'dms_smoking', 'dms_seatbelt'], 'harsh_braking' => ['harsh_braking', 'harsh_acceleration', 'harsh_cornering'],
            'overspeed' => ['speeding'], 'fcw' => ['adas_forward_collision', 'adas_headway', 'adas_lane_departure'], 'kantuk' => ['dms_fatigue_l1', 'dms_fatigue_l2'],
            'lainnya' => ['continuous_driving', 'insufficient_rest'],
        ];
        $composition = collect($groups)->map(fn ($types, $k) => ['key' => $k, 'count' => $weekEvents->whereIn('type', $types)->count()])->filter(fn ($g) => $g['count'] > 0)->values();
        $total = max(1, $composition->sum('count'));

        $bottom = $ranked->reverse()->take(5)->values();
        $coachingOpen = DriverCoaching::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereIn('status', ['OPEN', 'OVERDUE'])->orderBy('due_date')->limit(20)->get();
        $withCoaching = $coachingOpen->pluck('syop_driver_id');

        return [
            'week_start' => $ws->toDateString(), 'week_end' => $ws->copy()->endOfWeek()->toDateString(), 'targets' => $tg, 'simulation' => (bool) $this->settings->get('simulation'),
            // Event yang belum direview ikut dihitung sementara; jarak dari McEasy bila belum ada trip PWA.
            'provisional' => ['pending_events' => $weekEvents->where('review_status', DriverScoreEvent::NEW)->count(), 'total_events' => $weekEvents->count(), 'km_from_mceasy' => $ranked->where('km_source', 'mceasy')->count()],
            'kpis' => [
                'drivers' => $ranked->count(), 'avg_score' => $ranked->isEmpty() ? null : round($ranked->avg('score'), 1), 'prev_avg_score' => $prevAvg,
                'good_driver_pct' => $ranked->isEmpty() ? null : round($good / $ranked->count() * 100),
                'fatigue_events' => $fatigue->count(), 'fatigue_drivers' => $fatigue->pluck('syop_driver_id')->unique()->count(), 'fatigue_night_drivers' => $night->pluck('syop_driver_id')->unique()->count(),
                'p2h_compliance_pct' => $trips->isEmpty() ? null : round($p2hOk / $trips->count() * 100),
                'work_hour_violations' => $weekEvents->where('type', 'continuous_driving')->count(),
            ],
            'top' => $ranked->take(5)->values(), 'bottom' => $bottom->map(fn ($d) => $d + ['has_coaching' => $withCoaching->contains($d['syop_driver_id'])])->values(),
            'trend' => $trend, 'markers' => $this->settings->get('markers'),
            'composition' => $composition->map(fn ($g) => $g + ['pct' => round($g['count'] / $total * 100)])->values(),
            'coaching' => $coachingOpen,
            'decision' => $bottom->isEmpty() ? null : ['coach_count' => $bottom->filter(fn ($d) => $d['score'] < $tg['safety_good_score'])->count(), 'reward_count' => min(5, $ranked->filter(fn ($d) => $d['score'] >= 90)->count())],
        ];
    }

    /** @return Collection<int, DriverScoreEvent> */
    private function safetyEvents(?int $branchId, Carbon $from, Carbon $to): Collection
    {
        // VALID dan NEW (belum direview) sama-sama dihitung; FALSE_ALARM/EXCLUDED tidak. Yang NEW ditandai sementara di dashboard.
        return DriverScoreEvent::query()->whereIn('review_status', [DriverScoreEvent::VALID, DriverScoreEvent::NEW])->whereBetween('occurred_at', [$from, $to])
            ->whereIn('category', ['safety', 'behavior'])->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();
    }

    /**
     * Skor safety estimasi per driver di rentang bebas (mis. satu bulan) dari event alert (VALID + belum direview),
     * dengan jarak trip PWA atau, bila belum ada, GPS McEasy. Dipakai ranking Penilaian Driver untuk driver
     * yang belum punya skor bulanan resmi.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function alertDriverScores(?int $branchId, Carbon $from, Carbon $to): Collection
    {
        return $this->weeklyDriverScores($branchId, $from, $to, $this->scoring->settingsFor($from));
    }

    /**
     * Skor safety mingguan per driver = 100 − poin event VALID (safety+behavior) ÷ max(km, lantai) × 100 × skala.
     *
     * @param  array<string, mixed>  $cfg
     * @return Collection<int, array<string, mixed>>
     */
    private function weeklyDriverScores(?int $branchId, Carbon $from, Carbon $to, array $cfg): Collection
    {
        $trips = TripFact::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->whereNotNull('syop_driver_id')->whereBetween('started_at', [$from, $to])->get()->groupBy('syop_driver_id');
        $events = $this->safetyEvents($branchId, $from, $to)->filter(fn ($e) => $e->syop_driver_id)->groupBy('syop_driver_id');
        $driverIds = $trips->keys()->merge($events->keys())->unique()->values();
        $names = DriverTripScore::query()->whereIn('syop_driver_id', $driverIds)->pluck('driver_name', 'syop_driver_id')->all()
            + Driver::query()->whereIn('syop_driver_id', $driverIds)->pluck('name', 'syop_driver_id')->all();
        $branches = Branch::query()->pluck('code', 'id');

        // Driver yang punya event di luar trip PWA (belum ada trip, atau alert tanpa SPJ): jarak dari McEasy (per plat di event).
        $needPlates = $events->filter(fn ($ev, $id) => ! isset($trips[$id]) || $ev->contains(fn ($e) => ! $e->id_dsd))->flatten()->pluck('plate')->filter()->unique()->values()->all();
        $kmByPlate = $needPlates === [] ? [] : $this->mceasy->distanceByPlate($needPlates, $from, $to);

        return $driverIds->map(function ($driverId) use ($trips, $events, $cfg, $names, $branches, $kmByPlate) {
            $g = $trips[$driverId] ?? collect();
            $ev = $events[$driverId] ?? collect();
            $km = (float) $g->sum('km');
            $source = 'trips';
            $gpsKm = (float) $ev->pluck('plate')->filter()->unique()->sum(fn ($p) => $kmByPlate[$p] ?? 0);
            if ($gpsKm > $km) {
                $km = $gpsKm;
                $source = 'mceasy';
            }
            $points = $ev->sum(fn ($e) => (float) ($cfg['types'][$e->type]['points'] ?? 0));
            $score = max(0.0, 100 - $points / max($km, (float) $cfg['min_km_floor']) * 100 * (float) $cfg['scale']);
            $branchId = $g->first()?->branch_id ?? $ev->first()?->branch_id;

            return [
                'syop_driver_id' => (int) $driverId, 'name' => $names[$driverId] ?? (string) $driverId, 'branch' => $branches[$branchId] ?? null,
                'score' => round($score, 1), 'km' => round($km), 'km_source' => $source, 'fatigue' => $ev->filter(fn ($e) => str_starts_with($e->type, 'dms_fatigue'))->count(),
                'events' => $ev->count(), 'pending' => $ev->where('review_status', DriverScoreEvent::NEW)->count(),
            ];
        })->values();
    }

    // ──────────────────────────── Monitoring Center ────────────────────────────

    /** @return array<string, mixed> */
    public function monitoring(User $user, ?int $branchId): array
    {
        $tg = $this->settings->get('targets');
        $th = $this->settings->get('thresholds');
        $fleets = Fleet::query()->with('downtimes')->where('status', '!=', 'nonaktif')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();

        $live = collect($this->positions->positionsFor($user)['data'])->filter(fn ($p) => ($p['status'] ?? '') !== 'standby' && ! empty($p['kendaraan_plat']))
            ->when($branchId, fn ($c) => $c->filter(fn ($p) => ($p['driver']['branch']['id'] ?? null) === $branchId))->keyBy('kendaraan_plat');
        $states = VehicleState::query()->whereIn('plate', $fleets->pluck('plate_number'))->get()->keyBy('plate');
        // Trip berjalan yang tercatat di TMS (sinkron/simulasi) — pelengkap posisi live OSPOD untuk menentukan fase unit.
        $activeFacts = TripFact::query()->whereIn('plate', $fleets->pluck('plate_number'))->whereNull('sampai_pool_at')->where('started_at', '>=', now()->subHours(30))
            ->orderBy('started_at')->get()->keyBy('plate');

        $phase = ['jalan' => 0, 'loading' => 0, 'bongkar' => 0, 'idle' => 0, 'standby' => 0, 'maintenance' => 0];
        $phaseOf = ['mulai' => 'jalan', 'selesai_muat' => 'jalan', 'selesai' => 'jalan', 'perjalanan_pulang' => 'jalan', 'tiba_terminal' => 'loading', 'mulai_loading' => 'loading', 'tiba_customer' => 'bongkar', 'mulai_bongkar' => 'bongkar'];
        $units = [];
        foreach ($fleets as $f) {
            $p = $live[$f->plate_number] ?? null;
            $s = $states[$f->plate_number] ?? null;
            $inMaintenance = $f->status === 'maintenance' || $f->downtimes->contains(fn ($d) => $d->ended_at === null);
            $fact = $activeFacts[$f->plate_number] ?? null;
            $key = $inMaintenance ? 'maintenance' : ($p ? ($phaseOf[$p['status']] ?? 'jalan') : ($fact ? $this->factPhase($fact) : (($s && $s->idle_since) ? 'idle' : 'standby')));
            $phase[$key]++;
            // Lokasi HP driver (PWA) hanya jadi cadangan bila diaktifkan; default peta memakai GPS perangkat saja.
            $phone = config('telematics.map_phone_location') ? $p : null;
            $lat = $s?->latitude ?? ($phone['latitude'] ?? null);
            $lng = $s?->longitude ?? ($phone['longitude'] ?? null);
            if ($lat !== null && $lng !== null) {
                $units[] = ['plate' => $f->plate_number, 'lat' => (float) $lat, 'lng' => (float) $lng, 'phase' => $key, 'driver' => $p['driver']['nama'] ?? null, 'speed' => $s?->speed_kmh ?? ($phone['current_speed_kmh'] ?? null), 'source' => $s ? 'gps' : 'driver',
                    'fuel_l' => $s?->fuel_level_liters !== null ? round((float) $s->fuel_level_liters, 1) : null, 'fuel_cap' => $s?->fuel_capacity_liters !== null ? (float) $s->fuel_capacity_liters : null,
                    'dev_battery' => $s?->device_battery, 'dev_signal' => $s?->device_signal];
            }
        }

        $laytimeOver = $activeFacts->filter(fn ($t) => $this->factPhase($t) === 'bongkar' && $t->tiba_customer_at && $t->tiba_customer_at->diffInMinutes(now()) > $tg['laytime_limit_hours'] * 60)->count();

        $alerts = Alert::query()->where('status', '!=', 'CLOSED')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get()
            ->sortBy(fn ($a) => [self::SEVERITY_RANK[$a->severity] ?? 9, $a->sla_due_at?->timestamp ?? PHP_INT_MAX])->values();
        $critToday = Alert::query()->where('severity', 'critical')->whereNotNull('response_seconds')->where('occurred_at', '>=', now()->startOfDay())->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->avg('response_seconds');

        $devices = TelematicsDevice::query()->whereIn('plate', $fleets->pluck('plate_number'))->get();
        $online = $devices->filter(fn ($d) => $d->last_seen_at && $d->last_seen_at->gt(now()->subMinutes($th['device_offline_minutes'])))->count();

        $month = now()->format('Y-m');
        $cust = $this->customer($branchId, $month);
        $fleetD = $this->fleet($branchId, $month);
        $safety = $this->safety($branchId, null);
        $loadAvg = TripFact::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->where('started_at', '>=', now()->subDays(14))->whereNotNull('tiba_terminal_at')->whereNotNull('selesai_muat_at')->get()
            ->avg(fn ($t) => $t->tiba_terminal_at->diffInMinutes($t->selesai_muat_at));

        return [
            'generated_at' => now()->toIso8601String(), 'simulation' => (bool) $this->settings->get('simulation'), 'targets' => $tg,
            // Key browser (dibatasi per domain di Google Cloud); kosong = peta OpenStreetMap.
            'google_maps_key' => config('services.google_maps.key') ?: null,
            'kpis' => [
                'operating_units' => $fleets->count(), 'units_own' => $fleets->where('ownership', '!=', 'sewa')->count(), 'units_rented' => $fleets->where('ownership', 'sewa')->count(),
                'phase' => $phase, 'bongkar_laytime_over' => $laytimeOver, 'idle_engine_on' => $states->filter(fn ($s) => $s->idle_since)->count(), 'loading_avg_minutes' => $loadAvg ? round($loadAvg) : null,
                'open_alerts' => $alerts->count(), 'open_by_severity' => collect(self::SEVERITY_RANK)->map(fn ($r, $sev) => $alerts->where('severity', $sev)->count()),
                'critical_response_seconds' => $critToday ? (int) round($critToday) : null,
            ],
            'devices' => ['online' => $online, 'total' => $devices->count()],
            'units' => $units, 'geofences' => Geofence::query()->where('active', true)->when($branchId, fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $branchId)->orWhereNull('branch_id')))->get(),
            'alerts' => $alerts->take(30)->map(fn ($a) => $a->toArray() + ['sla_remaining_seconds' => $a->sla_due_at ? now()->diffInSeconds($a->sla_due_at, false) : null])->values(),
            'shipments' => $this->activeShipments($user, $branchId, $alerts, $th, $activeFacts),
            'pillars' => [
                'operational' => ['otif_pct' => $cust['kpis']['otif_pct'], 'losses_pct' => collect($cust['rows'])->isEmpty() ? null : round(collect($cust['rows'])->avg('losses_pct'), 2)],
                'fleet' => ['availability_pct' => $fleetD['kpis']['availability_pct'], 'avg_kml' => $fleetD['kpis']['avg_kml']],
                'driver' => ['avg_score' => $safety['kpis']['avg_score'], 'critical_events' => $alerts->where('severity', 'critical')->count()],
                'customer' => ['epod_hours' => $cust['kpis']['epod_hours'], 'eta_accuracy_pct' => $cust['kpis']['eta_accuracy_pct']],
            ],
            'shift' => $this->currentShift($branchId),
        ];
    }

    /** @param Collection<int, Alert> $alerts @param array<string, mixed> $th @return array<int, array<string, mixed>> */
    private function activeShipments(User $user, ?int $branchId, Collection $alerts, array $th, Collection $facts): array
    {
        $r = $this->shipments->list(['status' => 'open', 'per_page' => 100], $user);
        $windows = CustomerProfile::query()->pluck('window_end', 'customer_name');
        $fromOspod = $r['ok'] ? collect($r['data']['data'] ?? []) : collect();
        $names = Driver::query()->whereIn('syop_driver_id', $facts->pluck('syop_driver_id'))->pluck('name', 'syop_driver_id');
        $seen = $fromOspod->pluck('id_dsd')->all();
        $fromFacts = $facts->reject(fn ($t) => in_array($t->id_dsd, $seen, true))->map(fn ($t) => [
            'id_dsd' => $t->id_dsd, 'no_spj' => $t->no_spj, 'customer' => $t->customer, 'kendaraan' => $t->plate, 'driver' => ['nama' => $names[$t->syop_driver_id] ?? null, 'branch' => ['id' => $t->branch_id]],
            'volume_muatan_liter' => (float) $t->volume_muat_l, 'status_detail' => $this->factStatus($t), 'sla' => ['estimasi_tiba' => $t->eta_at?->toIso8601String()],
        ]);

        return $fromOspod->concat($fromFacts)->filter(fn ($s) => ($s['status_detail'] ?? 'open') !== 'open')
            ->when($branchId, fn ($c) => $c->filter(fn ($s) => ($s['driver']['branch']['id'] ?? null) === $branchId))
            ->map(function ($s) use ($alerts, $windows, $th) {
                $eta = $s['sla']['estimasi_tiba'] ?? null;
                $late = $eta ? (int) Carbon::parse($eta)->diffInMinutes(now(), false) : null;
                $hasAlert = $alerts->contains(fn ($a) => $a->id_dsd && (int) $a->id_dsd === (int) $s['id_dsd']);

                return [
                    'id_dsd' => $s['id_dsd'], 'no_spj' => $s['no_spj'], 'customer' => $s['customer'], 'plate' => $s['kendaraan'], 'driver' => $s['driver']['nama'] ?? null, 'driver_phone' => $s['driver']['no_telepon'] ?? null,
                    'volume_l' => $s['volume_muatan_liter'], 'status' => $s['status_detail'], 'eta' => $eta, 'window_end' => $windows[$s['customer']] ?? null,
                    'late_minutes' => $late !== null && $late > $th['eta_late_minutes'] ? $late : null, 'has_alert' => $hasAlert,
                ];
            })->values()->all();
    }

    private function factPhase(TripFact $t): string
    {
        return match (true) {
            $t->selesai_at !== null => 'jalan',
            $t->tiba_customer_at !== null => 'bongkar',
            $t->selesai_muat_at !== null => 'jalan',
            $t->tiba_terminal_at !== null => 'loading',
            default => 'jalan',
        };
    }

    private function factStatus(TripFact $t): string
    {
        return match (true) {
            $t->selesai_at !== null => 'selesai',
            $t->tiba_customer_at !== null => 'tiba_customer',
            $t->selesai_muat_at !== null => 'selesai_muat',
            $t->tiba_terminal_at !== null => 'tiba_terminal',
            default => 'mulai',
        };
    }

    /** @return array{name: string, start: string, end: string, handlers: array<int, string>}|null */
    private function currentShift(?int $branchId): ?array
    {
        $now = now()->format('H:i:s');
        $shift = MonitoringShift::query()->when($branchId, fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $branchId)->orWhereNull('branch_id')))->get()
            ->first(fn ($s) => $s->start_time <= $s->end_time ? ($now >= $s->start_time && $now < $s->end_time) : ($now >= $s->start_time || $now < $s->end_time));
        if (! $shift) {
            return null;
        }

        return [
            'name' => $shift->name, 'start' => substr($shift->start_time, 0, 5), 'end' => substr($shift->end_time, 0, 5),
            'handlers' => ShiftAssignment::query()->where('shift_id', $shift->id)->whereDate('date', today())->with('user')->get()->map(fn ($a) => $a->user?->name)->filter()->values()->all(),
        ];
    }
}
