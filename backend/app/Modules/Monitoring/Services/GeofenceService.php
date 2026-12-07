<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Monitoring\Models\Geofence;
use Illuminate\Support\Collection;

class GeofenceService
{
    /** Tipe lokasi resmi tempat aktivitas BBM (man hole, bottom loading, bongkar) sah dilakukan. */
    public const OFFICIAL_TYPES = ['terminal', 'depot', 'customer', 'site'];

    /** @var Collection<int, Geofence>|null */
    private ?Collection $cache = null;

    public static function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** Geofence aktif terdekat yang melingkupi titik, atau null. */
    public function containing(float $lat, float $lng): ?Geofence
    {
        $this->cache ??= Geofence::query()->where('active', true)->get();

        return $this->cache
            ->filter(fn (Geofence $g) => self::distanceMeters($lat, $lng, (float) $g->latitude, (float) $g->longitude) <= $g->radius_m)
            ->sortBy(fn (Geofence $g) => self::distanceMeters($lat, $lng, (float) $g->latitude, (float) $g->longitude))
            ->first();
    }

    public function isOfficial(?Geofence $geofence): bool
    {
        return $geofence !== null && in_array($geofence->type, self::OFFICIAL_TYPES, true);
    }

    public function forget(): void
    {
        $this->cache = null;
    }
}
