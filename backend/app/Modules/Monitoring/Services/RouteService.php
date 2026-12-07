<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Monitoring\Models\Route;
use App\Modules\Monitoring\Models\TripFact;
use App\Modules\Monitoring\Models\TripTelematics;
use Illuminate\Support\Collection;

/**
 * Master rute baku. Rute = pasangan (titik muat → tujuan). Dipakai untuk:
 *  - deviasi rute: jarak tempuh trip melebihi jarak baku + toleransi → alert & event skor SOP;
 *  - baseline BBM per rute (menggantikan baseline per kapasitas bila rute dikenal).
 * Rute disarankan dari riwayat trip (median jarak) lalu disetujui/diedit manusia.
 */
class RouteService
{
    public static function key(?string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', mb_strtolower((string) $value)));
    }

    public function match(?string $origin, ?string $destination): ?Route
    {
        if (self::key($origin) === '' || self::key($destination) === '') {
            return null;
        }

        return Route::query()->where('active', true)->where('origin_key', self::key($origin))->where('destination_key', self::key($destination))->first();
    }

    /**
     * Deviasi trip selesai terhadap rute bakunya. Null bila rute tak dikenal / jarak belum ada / masih dalam toleransi.
     *
     * @return array{route: Route, std_km: float, km: float, deviation_pct: float}|null
     */
    public function deviation(?Route $route, float $km): ?array
    {
        if (! $route || $km <= 0 || $route->std_km <= 0) {
            return null;
        }
        $pct = ($km - $route->std_km) / $route->std_km * 100;

        return $pct > $route->tolerance_pct ? ['route' => $route, 'std_km' => $route->std_km, 'km' => $km, 'deviation_pct' => round($pct, 1)] : null;
    }

    /**
     * Saran rute baru dari riwayat trip: pasangan muat→tujuan berulang, belum jadi master.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function suggest(?int $branchId, int $minTrips = 3): Collection
    {
        $known = Route::query()->get()->map(fn (Route $r) => $r->origin_key.'|'.$r->destination_key)->all();
        $trips = TripFact::query()->whereNotNull('origin')->whereNotNull('destination')->where('km', '>', 0)
            ->whereNotNull('sampai_pool_at')->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get();

        return $trips->groupBy(fn (TripFact $t) => self::key($t->origin).'|'.self::key($t->destination))
            ->reject(fn (Collection $g, string $k) => in_array($k, $known, true) || $g->count() < $minTrips)
            ->map(function (Collection $g) {
                $km = $g->pluck('km')->map(fn ($v) => (float) $v)->sort()->values();
                $kml = TripTelematics::query()->whereIn('id_dsd', $g->pluck('id_dsd'))->where('fuel_liters', '>', 0)->get()
                    ->map(fn ($t) => (float) $t->distance_km / (float) $t->fuel_liters)->sort()->values();

                return [
                    'origin' => $g->first()->origin, 'destination' => $g->first()->destination, 'branch_id' => $g->first()->branch_id,
                    'trips' => $g->count(), 'std_km' => round($this->median($km), 1),
                    'baseline_kml' => $kml->count() >= 3 ? round($this->median($kml), 2) : null,
                ];
            })->sortByDesc('trips')->values();
    }

    /** Baseline km/L sebuah unit di periode: rata-rata tertimbang jarak baseline rute dari trip-nya; null bila tak ada rute berbaseline. */
    public function unitBaselines(Collection $plates, \DateTimeInterface $start, \DateTimeInterface $end): Collection
    {
        $routes = Route::query()->whereNotNull('baseline_kml')->get()->keyBy('id');
        if ($routes->isEmpty()) {
            return collect();
        }

        return TripFact::query()->whereIn('plate', $plates)->whereIn('route_id', $routes->keys())->whereBetween('started_at', [$start, $end])->where('km', '>', 0)->get(['plate', 'route_id', 'km'])
            ->groupBy('plate')->map(function (Collection $g) use ($routes) {
                $km = $g->sum(fn ($t) => (float) $t->km);

                return $km > 0 ? round($g->sum(fn ($t) => (float) $t->km * $routes[$t->route_id]->baseline_kml) / $km, 2) : null;
            })->filter();
    }

    /** @param Collection<int, float> $sorted */
    private function median(Collection $sorted): float
    {
        $n = $sorted->count();

        return $n === 0 ? 0.0 : ($n % 2 ? $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2);
    }
}
