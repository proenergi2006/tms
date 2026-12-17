<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Fleet\Models\FuelLog;
use App\Modules\Monitoring\Models\Alert;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Data dashboard bergaya McEasy (status unit, jarak/durasi mengemudi, rangkuman bulanan, BBM) yang dihitung
 * dari API McEasy: GET /vehicles/statuses dan GET /trips (wajib vehicleId; jarak km, durasi HH:MM:SS).
 * Respons dicache supaya 60+ unit tidak membebani API.
 */
class McEasyDashboardService
{
    private const TZ = 'Asia/Jakarta';

    private const OFFLINE_MINUTES = 15;

    /** @return array<string, mixed> */
    private function config(): array
    {
        return (array) config('telematics.vendors.mceasy');
    }

    public function configured(): bool
    {
        $c = $this->config();

        return ! empty($c['token']) && ! empty($c['base_url']);
    }

    /** @return array<int, string> Plat yang boleh dilihat: TELEMATICS_MCEASY_PLATES atau armada (per cabang). */
    private function plates(User $user, ?int $branchId): array
    {
        $only = array_values(array_filter(array_map('trim', explode(',', (string) ($this->config()['plates'] ?? '')))));
        $branch = $user->isBranchScoped() ? (int) $user->branch_id : $branchId;
        if ($only !== [] && ! $branch) {
            return $only;
        }
        $q = Fleet::query()->whereNotNull('plate_number')->when($branch, fn ($w) => $w->where('branch_id', $branch));
        if ($only !== []) {
            $q->whereIn('plate_number', $only);
        }

        return $q->pluck('plate_number')->all();
    }

    /**
     * Status semua unit (satu record per plat; perangkat GPS didahulukan dari "- CAM").
     *
     * @return array<string, array<string, mixed>> plat → unit
     */
    private function vehicles(): array
    {
        $c = $this->config();

        return Cache::remember('mceasy.dash.vehicles', 60, function () use ($c) {
            try {
                $r = Http::withToken((string) $c['token'])->acceptJson()->timeout(30)->get(rtrim((string) $c['base_url'], '/').'/vehicles/statuses');
            } catch (Throwable $e) {
                Log::warning('McEasy dashboard: gagal mengambil status unit.', ['exception' => $e->getMessage()]);

                return [];
            }
            if (! $r->successful()) {
                return [];
            }

            $units = [];
            foreach ((array) $r->json('data') as $row) {
                if (! is_array($row) || empty($row['licensePlate'])) {
                    continue;
                }
                $raw = (string) $row['licensePlate'];
                $plate = trim((string) preg_replace('/\s*-\s*CAM$/i', '', $raw));
                $isCam = $plate !== $raw;
                // Perangkat GPS (bukan CAM) jadi acuan; CAM hanya dipakai bila GPS tidak ada.
                if (isset($units[$plate]) && ! $units[$plate]['is_cam'] && $isCam) {
                    continue;
                }
                $last = ! empty($row['lastPacket']) ? Carbon::parse($row['lastPacket']) : null;
                $capacity = (float) ($row['fuelCapacity'] ?? 0);
                $level = (float) ($row['fuelFiltered'] ?? 0);
                $units[$plate] = [
                    'plate' => $plate, 'vehicle_id' => $row['vehicleId'] ?? null, 'is_cam' => $isCam,
                    'state' => $this->state($row, $last),
                    'speed' => (float) ($row['speed'] ?? 0), 'engine_on' => (bool) ($row['engineOn'] ?? false),
                    'last_seen_at' => $last?->setTimezone(config('app.timezone'))->toIso8601String(),
                    'fuel_liters' => $capacity > 0 ? round($level, 1) : null, 'fuel_capacity' => $capacity > 0 ? round($capacity, 1) : null,
                    'fuel_pct' => $capacity > 0 ? (int) round($level / $capacity * 100) : null,
                    'lat' => is_numeric($row['latitude'] ?? null) ? (float) $row['latitude'] : null, 'lng' => is_numeric($row['longitude'] ?? null) ? (float) $row['longitude'] : null,
                    'sum_distance_km' => round((float) ($row['sumDistance'] ?? 0), 1),
                    'drive_time' => (string) ($row['sumDrivetimeFormatted'] ?? ''),
                ];
            }

            return $units;
        });
    }

    /** @param array<string, mixed> $row */
    private function state(array $row, ?Carbon $last): string
    {
        if (($row['calculatedMotionStatus'] ?? null) === 'O' || ! $last || $last->lt(now()->subMinutes(self::OFFLINE_MINUTES))) {
            return 'offline';
        }
        if ((float) ($row['speed'] ?? 0) > 0 || ($row['motionStatus'] ?? null) === 'M') {
            return 'berjalan';
        }

        return ! empty($row['engineOn']) ? 'diam' : 'parkir';
    }

    /**
     * Ringkasan perjalanan tiap unit di satu rentang (GET /trips per vehicleId, paralel, cache 10 menit).
     *
     * @param  array<int, int>  $ids  vehicleId McEasy
     * @return array<int, array<string, mixed>> vehicleId → ringkasan
     */
    private function trips(array $ids, Carbon $from, Carbon $to): array
    {
        $c = $this->config();
        $start = $from->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s.000\Z');
        $end = $to->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s.000\Z');
        $out = [];
        $missing = [];
        foreach (array_unique($ids) as $id) {
            $hit = Cache::get("mceasy.dash.trips3.{$id}.{$start}.{$end}");
            if ($hit !== null) {
                $out[$id] = $hit;
            } else {
                $missing[] = $id;
            }
        }

        foreach (array_chunk($missing, 20) as $chunk) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $c, $start, $end) {
                    return array_map(fn ($id) => $pool->as((string) $id)->withToken((string) $c['token'])->acceptJson()->timeout(40)
                        ->get(rtrim((string) $c['base_url'], '/').'/trips', ['vehicleId' => $id, 'startDate' => $start, 'endDate' => $end]), $chunk);
                });
            } catch (Throwable $e) {
                Log::warning('McEasy dashboard: gagal mengambil trip.', ['exception' => $e->getMessage()]);

                continue;
            }
            foreach ($chunk as $id) {
                $r = $responses[(string) $id] ?? null;
                if (! $r instanceof \Illuminate\Http\Client\Response || ! $r->successful() || ! is_array($r->json('data'))) {
                    continue;
                }
                $out[$id] = $this->summarize((array) $r->json('data'));
                Cache::put("mceasy.dash.trips3.{$id}.{$start}.{$end}", $out[$id], 600);
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function summarize(array $data): array
    {
        $trips = array_values(array_filter((array) ($data['summaryTrips'] ?? []), fn ($t) => is_array($t) && ($t['type'] ?? 'M') === 'M'));
        $daily = [];
        $segments = [];
        $max = 0.0;
        foreach ($trips as $t) {
            $segments[] = [
                'start' => Carbon::parse($t['startTime'])->utc()->toIso8601String(), 'stop' => Carbon::parse($t['stopTime'])->utc()->toIso8601String(),
                'km' => (float) ($t['tripMileage'] ?? 0), 'max' => (float) ($t['maxSpeed'] ?? 0),
            ];
            $day = Carbon::parse($t['startTime'])->setTimezone(self::TZ)->toDateString();
            $secs = (int) max(0, Carbon::parse($t['startTime'])->diffInSeconds(Carbon::parse($t['stopTime']), false));
            $daily[$day]['km'] = ($daily[$day]['km'] ?? 0) + (float) ($t['tripMileage'] ?? 0);
            $daily[$day]['sec'] = ($daily[$day]['sec'] ?? 0) + $secs;
            $max = max($max, (float) ($t['maxSpeed'] ?? 0));
        }

        return [
            'distance_km' => round((float) ($data['totalMovingTripDistance'] ?? 0), 2),
            'trips' => count($trips),
            'moving_seconds' => $this->seconds((string) ($data['totalMovingTripDuration'] ?? '')),
            'stop_seconds' => $this->seconds((string) ($data['totalHourStop'] ?? '')),
            'engine_seconds' => $this->seconds((string) ($data['totalHourStart'] ?? '')),
            'max_speed' => $max,
            'daily' => $daily,
            'segments' => $segments,
        ];
    }

    /** "58:37:17" → detik (jam bisa lebih dari 24). */
    private function seconds(string $hms): int
    {
        return preg_match('/^(\d+):(\d{2}):(\d{2})$/', trim($hms), $m) ? ((int) $m[1] * 3600) + ((int) $m[2] * 60) + (int) $m[3] : 0;
    }

    /**
     * Unit yang boleh dilihat user (satu record per plat), dipakai layanan laporan.
     *
     * @return array<string, array<string, mixed>>
     */
    public function unitsFor(User $user, ?int $branchId): array
    {
        return $this->configured() ? $this->scoped($this->vehicles(), $this->plates($user, $branchId)) : [];
    }

    /**
     * Ringkasan /trips per vehicleId (cache 10 menit), termasuk segmen perjalanan dan rekap harian.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function tripData(array $ids, Carbon $from, Carbon $to): array
    {
        return $this->trips($ids, $from, $to);
    }

    /** @param array<string, array<string, mixed>> $units @param array<int, string> $plates @return array<string, array<string, mixed>> */
    private function scoped(array $units, array $plates): array
    {
        return array_intersect_key($units, array_flip($plates));
    }

    /**
     * Jarak tempuh (km) tiap plat di satu rentang, dari GET /trips McEasy. Dipakai Driver Safety sebagai
     * penyebut "event per 100 km" saat belum ada trip PWA.
     *
     * @param  array<int, string>  $plates
     * @return array<string, float> plat → km
     */
    public function distanceByPlate(array $plates, Carbon $from, Carbon $to): array
    {
        if (! $this->configured() || $plates === []) {
            return [];
        }
        $units = $this->scoped($this->vehicles(), $plates);
        $trips = $this->trips(array_values(array_filter(array_column($units, 'vehicle_id'))), $from, $to);
        $out = [];
        foreach ($units as $plate => $u) {
            $out[$plate] = (float) ($trips[$u['vehicle_id']]['distance_km'] ?? 0);
        }

        return $out;
    }

    /**
     * Tab Kendaraan + Bahan Bakar: status unit, 7 hari terakhir per unit dan per hari.
     *
     * @return array<string, mixed>
     */
    public function overview(User $user, ?int $branchId): array
    {
        if (! $this->configured()) {
            return ['available' => false];
        }
        $units = $this->scoped($this->vehicles(), $this->plates($user, $branchId));
        $counts = ['berjalan' => 0, 'diam' => 0, 'parkir' => 0, 'offline' => 0];
        foreach ($units as $u) {
            $counts[$u['state']]++;
        }

        $to = now(self::TZ);
        $from = $to->copy()->subDays(6)->startOfDay();
        $trips = $this->trips(array_values(array_filter(array_column($units, 'vehicle_id'))), $from, $to);

        $days = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $days[$d->toDateString()] = ['date' => $d->toDateString(), 'distance_km' => 0.0, 'drive_minutes' => 0];
        }
        $perUnit = [];
        foreach ($units as $plate => $u) {
            $t = $trips[$u['vehicle_id']] ?? null;
            if (! $t) {
                continue;
            }
            $perUnit[] = ['plate' => $plate, 'distance_km' => round($t['distance_km'], 1), 'drive_minutes' => (int) round($t['moving_seconds'] / 60)];
            foreach ($t['daily'] as $day => $v) {
                if (isset($days[$day])) {
                    $days[$day]['distance_km'] = round($days[$day]['distance_km'] + $v['km'], 1);
                    $days[$day]['drive_minutes'] += (int) round($v['sec'] / 60);
                }
            }
        }
        usort($perUnit, fn ($a, $b) => $b['distance_km'] <=> $a['distance_km']);

        return [
            'available' => true, 'counts' => $counts + ['total' => count($units)],
            'units' => array_values($units), 'per_unit' => array_slice($perUnit, 0, 20), 'daily' => array_values($days),
        ];
    }

    /**
     * Tab Rangkuman: KPI satu bulan (dibanding bulan lalu), tabel 3 bulan, top 20 jarak, pelanggaran.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user, ?int $branchId, string $month): array
    {
        if (! $this->configured()) {
            return ['available' => false];
        }
        $units = $this->scoped($this->vehicles(), $this->plates($user, $branchId));
        $ids = array_values(array_filter(array_column($units, 'vehicle_id')));
        $base = Carbon::createFromFormat('Y-m', $month, self::TZ)->startOfMonth();

        $kml = max(0.1, (float) ($this->config()['fuel_kml'] ?? 3));
        $price = (float) ($this->config()['fuel_price'] ?? 6800);
        $months = [];
        $perUnit = [];
        foreach ([2, 1, 0] as $back) {
            $start = $base->copy()->subMonths($back)->startOfMonth();
            $end = $start->copy()->endOfMonth()->min(now(self::TZ));
            $trips = $start->gt(now(self::TZ)) ? [] : $this->trips($ids, $start, $end);
            $agg = ['month' => $start->format('Y-m'), 'label' => $start->locale(ReportText::english() ? 'en' : 'id')->translatedFormat('F Y'), 'distance_km' => 0.0, 'trips' => 0, 'moving_seconds' => 0, 'stop_seconds' => 0, 'engine_seconds' => 0, 'idle_seconds' => 0, 'max_speed' => 0.0, 'active_units' => 0];
            foreach ($units as $plate => $u) {
                $t = $trips[$u['vehicle_id']] ?? null;
                if (! $t) {
                    continue;
                }
                $agg['distance_km'] += $t['distance_km'];
                $agg['trips'] += $t['trips'];
                $agg['moving_seconds'] += $t['moving_seconds'];
                $agg['stop_seconds'] += $t['stop_seconds'];
                $agg['engine_seconds'] += $t['engine_seconds'];
                $agg['idle_seconds'] += max(0, $t['engine_seconds'] - $t['moving_seconds']);
                $agg['max_speed'] = max($agg['max_speed'], $t['max_speed']);
                $agg['active_units'] += $t['distance_km'] > 0 ? 1 : 0;
                $perUnit[$plate][$agg['month']] = ['km' => $t['distance_km'], 'sec' => $t['moving_seconds']];
            }
            $agg['distance_km'] = round($agg['distance_km'], 2);
            $agg['avg_speed'] = $agg['moving_seconds'] > 0 ? round($agg['distance_km'] / ($agg['moving_seconds'] / 3600), 2) : 0;
            $agg['idle_pct'] = $agg['engine_seconds'] > 0 ? round($agg['idle_seconds'] / $agg['engine_seconds'] * 100, 1) : 0;
            $agg['fuel_liters'] = round($agg['distance_km'] / $kml, 2);
            $agg['fuel_cost'] = (int) round($agg['distance_km'] / $kml * $price);
            $months[] = $agg;
        }

        $current = $base->format('Y-m');
        // Top 20 mengikuti McEasy: akumulasi tiga bulan yang ditampilkan.
        $top = collect($perUnit)->map(fn ($v, $plate) => [
            'plate' => $plate, 'distance_km' => round(array_sum(array_column($v, 'km')), 2), 'fuel_liters' => round(array_sum(array_column($v, 'km')) / $kml, 2),
            'drive_minutes' => (int) round(array_sum(array_column($v, 'sec')) / 60),
        ])
            ->filter(fn ($r) => $r['distance_km'] > 0)->sortByDesc('distance_km')->take(20)->values()->all();

        $alerts = Alert::query()->where('source', 'vendor')->whereBetween('occurred_at', [$base->copy()->setTimezone('UTC'), $base->copy()->endOfMonth()->setTimezone('UTC')])
            ->whereIn('plate', array_keys($units))->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');
        $violations = [
            ['key' => 'overspeed', 'label' => 'Overspeed', 'total' => (int) (($alerts['overspeed'] ?? 0) + ($alerts['speeding'] ?? 0))],
            ['key' => 'harsh_acceleration', 'label' => ReportText::tr('Akselerasi Mendadak'), 'total' => (int) ($alerts['harsh_acceleration'] ?? 0)],
            ['key' => 'harsh_braking', 'label' => ReportText::tr('Pengereman Mendadak'), 'total' => (int) ($alerts['harsh_braking'] ?? 0)],
            ['key' => 'harsh_cornering', 'label' => ReportText::tr('Belok Tajam'), 'total' => (int) ($alerts['harsh_cornering'] ?? 0)],
        ];

        return ['available' => true, 'month' => $current, 'units_count' => count($units), 'fuel_standard' => ['kml' => $kml, 'price' => $price, 'cost_per_km' => round($price / $kml, 2)], 'months' => $months, 'top_distance' => $top, 'violations' => $violations];
    }

    /**
     * Tab Bahan Bakar: standar = jarak GPS ÷ km/L; aktual = liter di log BBM TMS (API McEasy tidak punya
     * konsumsi/pengisian). Selisih hanya dihitung untuk unit yang punya log supaya sebanding.
     *
     * @return array<string, mixed>
     */
    public function fuel(User $user, ?int $branchId, Carbon $from, Carbon $to, ?string $type = null, ?string $plate = null): array
    {
        if (! $this->configured()) {
            return ['available' => false];
        }
        $units = $this->scoped($this->vehicles(), $this->plates($user, $branchId));

        // Jenis kendaraan = merek/model di master Armada (seperti "QUESTER/CWE280" di McEasy), cadangan jenis armada.
        $master = Fleet::query()->whereIn('plate_number', array_keys($units))->get(['plate_number', 'brand', 'model', 'fleet_type'])->keyBy('plate_number');
        $typeOf = [];
        foreach (array_keys($units) as $p) {
            $f = $master[$p] ?? null;
            $typeOf[$p] = ($f ? (implode('/', array_filter([trim((string) $f->brand), trim((string) $f->model)])) ?: trim((string) $f->fleet_type)) : '') ?: 'Belum diisi';
        }
        $filters = ['types' => collect($typeOf)->unique()->sort()->values()->all(), 'plates' => collect(array_keys($units))->sort()->values()->all()];
        $units = array_filter($units, fn ($p) => (! $type || $typeOf[$p] === $type) && (! $plate || $p === $plate), ARRAY_FILTER_USE_KEY);

        $ids = array_values(array_filter(array_column($units, 'vehicle_id')));
        $kml = max(0.1, (float) ($this->config()['fuel_kml'] ?? 3));
        $price = (float) ($this->config()['fuel_price'] ?? 6800);
        // Standar km/L per jenis kendaraan (Pengaturan Monitoring); jenis tanpa standar memakai km/L bawaan.
        $byType = (array) (app(SettingsService::class)->get('mceasy_fuel_kml_by_type') ?? []);
        $kmlOf = fn (string $p) => max(0.1, (float) ($byType[$typeOf[$p] ?? ''] ?? $kml));
        $std = fn (float $km, string $p) => round($km / $kmlOf($p), 2);

        $first = $to->copy()->startOfMonth()->subMonths(5);
        $logs = FuelLog::query()->with('fleet:id,plate_number')->whereDate('log_date', '>=', $first->toDateString())->whereDate('log_date', '<=', $to->toDateString())
            ->whereHas('fleet', fn ($q) => $q->whereIn('plate_number', array_keys($units)))->get();
        $between = fn (Carbon $a, Carbon $b) => $logs->filter(fn ($l) => $l->log_date->toDateString() >= $a->toDateString() && $l->log_date->toDateString() <= $b->toDateString());

        // Periode terpilih
        $trips = $this->trips($ids, $from, $to);
        $inRange = $between($from, $to)->groupBy(fn ($l) => $l->fleet->plate_number);
        $rows = [];
        $daily = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $daily[$d->toDateString()] = ['date' => $d->toDateString(), 'standard' => 0.0, 'actual' => null];
        }
        foreach ($units as $plate => $u) {
            $t = $trips[$u['vehicle_id']] ?? null;
            $km = (float) ($t['distance_km'] ?? 0);
            $actual = isset($inRange[$plate]) ? round((float) $inRange[$plate]->sum('liters'), 2) : null;
            $rows[] = ['plate' => $plate, 'distance_km' => round($km, 2), 'drive_seconds' => (int) ($t['moving_seconds'] ?? 0), 'type' => $typeOf[$plate], 'kml' => $kmlOf($plate), 'standard' => $std($km, $plate), 'actual' => $actual, 'diff' => $actual === null ? null : round($std($km, $plate) - $actual, 2)];
            foreach ($t['daily'] ?? [] as $day => $v) {
                if (isset($daily[$day])) {
                    $daily[$day]['standard'] = round($daily[$day]['standard'] + $v['km'] / $kmlOf($plate), 2);
                }
            }
        }
        foreach ($between($from, $to) as $l) {
            $day = $l->log_date->toDateString();
            if (isset($daily[$day])) {
                $daily[$day]['actual'] = round((float) $daily[$day]['actual'] + (float) $l->liters, 2);
            }
        }

        $logged = collect($rows)->whereNotNull('actual');
        $refills = $between($from, $to);

        // Enam bulan terakhir
        $months = [];
        for ($i = 0; $i < 6; $i++) {
            $start = $first->copy()->addMonths($i);
            $end = $start->copy()->endOfMonth()->min(now(self::TZ));
            $mt = $start->gt(now(self::TZ)) ? [] : $this->trips($ids, $start, $end);
            $ml = $between($start, $end)->groupBy(fn ($l) => $l->fleet->plate_number);
            $m = ['month' => $start->format('Y-m'), 'label' => $start->locale(ReportText::english() ? 'en' : 'id')->translatedFormat('M Y'), 'distance_km' => 0.0, 'actual' => null, 'kml' => null, 'vehicles' => 0, 'inefficient' => 0];
            $loggedKm = 0.0;
            foreach ($units as $plate => $u) {
                $km = (float) ($mt[$u['vehicle_id']]['distance_km'] ?? 0);
                $m['distance_km'] += $km;
                $m['standard_raw'] = ($m['standard_raw'] ?? 0.0) + $km / $kmlOf($plate);
                $m['vehicles'] += $km > 0 ? 1 : 0;
                if (isset($ml[$plate])) {
                    $liters = (float) $ml[$plate]->sum('liters');
                    $m['actual'] = round((float) $m['actual'] + $liters, 2);
                    $loggedKm += $km;
                    $m['inefficient'] += $km > 0 && $liters > $km / $kmlOf($plate) ? 1 : 0;
                }
            }
            $m['distance_km'] = round($m['distance_km'], 2);
            $m['standard'] = round((float) ($m['standard_raw'] ?? 0), 2);
            unset($m['standard_raw']);
            $m['kml'] = $m['actual'] > 0 && $loggedKm > 0 ? round($loggedKm / $m['actual'], 2) : null;
            $months[] = $m;
        }

        $violations = Alert::query()->where('source', 'vendor')->whereBetween('occurred_at', [$from->copy()->setTimezone('UTC'), $to->copy()->setTimezone('UTC')])
            ->whereIn('plate', array_keys($units))->get(['plate']);
        $distance = round((float) collect($rows)->sum('distance_km'), 2);

        return [
            'available' => true, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'rows' => $rows,
            'standard' => ['kml' => $kml, 'price' => $price, 'by_type' => $byType],
            'filters' => $filters, 'selected_plates' => array_keys($units),
            'summary' => [
                'distance_km' => $distance, 'drive_seconds' => (int) collect($rows)->sum('drive_seconds'),
                'standard_liters' => round((float) collect($rows)->sum('standard'), 2), 'standard_cost' => (int) round(collect($rows)->sum('standard') * $price),
                'actual_liters' => $logged->isEmpty() ? null : round((float) $logged->sum('actual'), 2),
                'actual_cost' => $logged->isEmpty() ? null : (int) round($logged->sum('actual') * $price),
                'diff_liters' => $logged->isEmpty() ? null : round((float) $logged->sum('diff'), 2),
                'diff_cost' => $logged->isEmpty() ? null : (int) round($logged->sum('diff') * $price),
            ],
            'refills' => ['count' => $refills->count(), 'liters' => round((float) $refills->sum('liters'), 2), 'vehicles' => $refills->pluck('fleet_id')->unique()->count()],
            'violations' => ['count' => $violations->count(), 'vehicles' => $violations->pluck('plate')->unique()->count()],
            'top_usage' => collect($rows)->filter(fn ($r) => $r['standard'] > 0 || $r['actual'] > 0)->sortByDesc(fn ($r) => $r['actual'] ?? $r['standard'])->take(20)->values()->all(),
            'top_inefficient' => collect($rows)->filter(fn ($r) => $r['diff'] !== null && $r['diff'] < 0)->sortBy('diff')->take(20)->values()->all(),
            'daily' => array_values($daily), 'months' => $months,
        ];
    }
}
