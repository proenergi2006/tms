<?php

namespace App\Modules\Monitoring\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Geofence dari McEasy (GET /geofences) dalam bentuk siap digambar di peta TMS: lingkaran atau poligon.
 * Format polyData/circData belum terkonfirmasi di server nyata, jadi parser menerima beberapa bentuk umum
 * (JSON, "lat,lng,radius", pasangan koordinat, WKT) dan MELEWATI geofence yang tidak terbaca.
 */
class McEasyGeofenceService
{
    /** @return array{items: array<int, array<string, mixed>>, skipped: int} */
    public function all(): array
    {
        $c = (array) config('telematics.vendors.mceasy');
        if (empty($c['token']) || empty($c['base_url'])) {
            return ['items' => [], 'skipped' => 0];
        }

        return Cache::remember('mceasy.map.geofences', 600, function () use ($c) {
            try {
                $r = Http::withToken((string) $c['token'])->acceptJson()->timeout(30)->get(rtrim((string) $c['base_url'], '/').'/geofences');
            } catch (Throwable) {
                return ['items' => [], 'skipped' => 0];
            }
            if (! $r->successful()) {
                return ['items' => [], 'skipped' => 0];
            }

            $items = [];
            $skipped = 0;
            foreach ((array) $r->json('data') as $g) {
                if (! is_array($g)) {
                    continue;
                }
                $shape = $this->shape($g);
                if ($shape === null) {
                    $skipped++;

                    continue;
                }
                $items[] = ['id' => (int) ($g['geofenceId'] ?? 0), 'name' => (string) ($g['fenceName'] ?? ''), 'category' => $g['category'] ?? null] + $shape;
            }

            return ['items' => $items, 'skipped' => $skipped];
        });
    }

    /** @param array<string, mixed> $g @return array<string, mixed>|null */
    public function shape(array $g): ?array
    {
        $circle = $this->circle($g['circData'] ?? null);
        if ($circle !== null) {
            return ['type' => 'circle'] + $circle;
        }
        $poly = $this->polygon($g['polyData'] ?? null);

        return $poly !== null ? ['type' => 'polygon', 'points' => $poly] : null;
    }

    private function decode(mixed $v): mixed
    {
        if (is_string($v)) {
            $t = trim($v);
            if ($t === '') {
                return null;
            }
            $json = json_decode($t, true);

            return json_last_error() === JSON_ERROR_NONE ? $json : $t;
        }

        return $v;
    }

    /** @return array{lat: float, lng: float, radius_m: float}|null */
    private function circle(mixed $v): ?array
    {
        $v = $this->decode($v);
        if (is_array($v)) {
            $lat = $v['lat'] ?? $v['latitude'] ?? $v['center']['lat'] ?? $v['center']['latitude'] ?? $v[0] ?? null;
            $lng = $v['lng'] ?? $v['lon'] ?? $v['longitude'] ?? $v['center']['lng'] ?? $v['center']['longitude'] ?? $v[1] ?? null;
            $rad = $v['radius'] ?? $v['radius_m'] ?? $v['r'] ?? $v[2] ?? null;
        } elseif (is_string($v) && preg_match_all('/-?\d+(?:\.\d+)?/', $v, $m) && count($m[0]) >= 3) {
            [$lat, $lng, $rad] = array_map('floatval', array_slice($m[0], 0, 3));
        } else {
            return null;
        }
        if (! is_numeric($lat) || ! is_numeric($lng) || ! is_numeric($rad) || (float) $rad <= 0) {
            return null;
        }
        [$lat, $lng] = $this->orient((float) $lat, (float) $lng);

        return ['lat' => $lat, 'lng' => $lng, 'radius_m' => (float) $rad];
    }

    /** @return array<int, array{0: float, 1: float}>|null */
    private function polygon(mixed $v): ?array
    {
        $v = $this->decode($v);
        $pairs = [];
        if (is_array($v)) {
            $list = isset($v['coordinates']) ? ($v['coordinates'][0] ?? $v['coordinates']) : $v;
            foreach ((array) $list as $p) {
                if (is_array($p) && isset($p['lat'], $p['lng'])) {
                    $pairs[] = [(float) $p['lat'], (float) $p['lng']];
                } elseif (is_array($p) && isset($p['latitude'], $p['longitude'])) {
                    $pairs[] = [(float) $p['latitude'], (float) $p['longitude']];
                } elseif (is_array($p) && count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1])) {
                    $pairs[] = $this->orient((float) $p[0], (float) $p[1]);
                }
            }
        } elseif (is_string($v) && preg_match_all('/(-?\d+(?:\.\d+)?)[\s,]+(-?\d+(?:\.\d+)?)/', $v, $m, PREG_SET_ORDER)) {
            foreach ($m as $p) {
                $pairs[] = $this->orient((float) $p[1], (float) $p[2]);
            }
        }

        return count($pairs) >= 3 ? $pairs : null;
    }

    /** Pasangan angka bisa (lat,lng) atau (lng,lat); koordinat Indonesia lat -11..6, lng 95..141. @return array{0: float, 1: float} */
    private function orient(float $a, float $b): array
    {
        return ($a >= 95 && $a <= 141 && $b >= -11 && $b <= 6) ? [$b, $a] : [$a, $b];
    }
}
