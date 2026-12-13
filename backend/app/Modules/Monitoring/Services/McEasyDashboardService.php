<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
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
            $hit = Cache::get("mceasy.dash.trips2.{$id}.{$start}.{$end}");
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
                Cache::put("mceasy.dash.trips2.{$id}.{$start}.{$end}", $out[$id], 600);
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function summarize(array $data): array
    {
        $trips = array_values(array_filter((array) ($data['summaryTrips'] ?? []), fn ($t) => is_array($t) && ($t['type'] ?? 'M') === 'M'));
        $daily = [];
        $max = 0.0;
        foreach ($trips as $t) {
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
        ];
    }

    /** "58:37:17" → detik (jam bisa lebih dari 24). */
    private function seconds(string $hms): int
    {
        return preg_match('/^(\d+):(\d{2}):(\d{2})$/', trim($hms), $m) ? ((int) $m[1] * 3600) + ((int) $m[2] * 60) + (int) $m[3] : 0;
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
            $agg = ['month' => $start->format('Y-m'), 'label' => $start->locale('id')->translatedFormat('F Y'), 'distance_km' => 0.0, 'trips' => 0, 'moving_seconds' => 0, 'stop_seconds' => 0, 'engine_seconds' => 0, 'idle_seconds' => 0, 'max_speed' => 0.0, 'active_units' => 0];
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
            ['key' => 'harsh_acceleration', 'label' => 'Akselerasi Mendadak', 'total' => (int) ($alerts['harsh_acceleration'] ?? 0)],
            ['key' => 'harsh_braking', 'label' => 'Pengereman Mendadak', 'total' => (int) ($alerts['harsh_braking'] ?? 0)],
            ['key' => 'harsh_cornering', 'label' => 'Belok Tajam', 'total' => (int) ($alerts['harsh_cornering'] ?? 0)],
        ];

        return ['available' => true, 'month' => $current, 'units_count' => count($units), 'fuel_standard' => ['kml' => $kml, 'price' => $price, 'cost_per_km' => round($price / $kml, 2)], 'months' => $months, 'top_distance' => $top, 'violations' => $violations];
    }
}
