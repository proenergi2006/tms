<?php

namespace App\Modules\Monitoring\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Koordinat → nama jalan. Dengan GOOGLE_MAPS_API_KEY memakai Google Geocoding; tanpa kunci memakai
 * OpenStreetMap (Nominatim: gratis, maksimal 1 permintaan per detik, hasil wajib disimpan).
 * TMS_GEOCODER=off mematikan keduanya.
 */
class ReverseGeocoder
{
    public function address(?float $lat, ?float $lng): ?string
    {
        if (config('services.geocoder') === 'off' || $lat === null || $lng === null || ($lat == 0.0 && $lng == 0.0)) {
            return null;
        }
        // Dibulatkan ~11 m supaya titik berdekatan memakai hasil yang sama.
        $at = number_format($lat, 4, '.', '').','.number_format($lng, 4, '.', '');
        $hit = Cache::get("geocode.{$at}");
        if ($hit !== null) {
            return $hit ?: null;
        }

        $key = (string) config('services.google_maps.key');
        try {
            $address = $key !== '' ? $this->google($at, $key) : $this->openStreetMap($at);
        } catch (Throwable) {
            $address = '';
        }
        if ($address === null) {
            return null; // antrean OpenStreetMap penuh — coba lagi nanti, jangan disimpan sebagai gagal
        }
        Cache::put("geocode.{$at}", $address, $address === '' ? 600 : 60 * 60 * 24 * 30);

        return $address ?: null;
    }

    private function google(string $at, string $key): string
    {
        $r = Http::timeout(8)->get('https://maps.googleapis.com/maps/api/geocode/json', ['latlng' => $at, 'key' => $key, 'language' => 'id']);

        return $r->successful() ? (string) $r->json('results.0.formatted_address', '') : '';
    }

    private function openStreetMap(string $at): ?string
    {
        for ($i = 0; ! Cache::add('geocode.osm.slot', 1, 1); $i++) {
            if ($i >= 4) {
                return null;
            }
            Sleep::for(300)->milliseconds();
        }
        [$lat, $lng] = explode(',', $at);
        $r = Http::timeout(8)->withUserAgent('TMS-Fleet/1.0')->get('https://nominatim.openstreetmap.org/reverse', [
            'format' => 'jsonv2', 'lat' => $lat, 'lon' => $lng, 'zoom' => 17, 'accept-language' => 'id',
        ]);
        if (! $r->successful()) {
            return '';
        }
        $a = (array) $r->json('address', []);
        $parts = [$a['road'] ?? null, $a['village'] ?? $a['suburb'] ?? $a['neighbourhood'] ?? null, $a['city'] ?? $a['town'] ?? $a['county'] ?? $a['municipality'] ?? null];

        return implode(', ', array_unique(array_filter($parts))) ?: (string) $r->json('display_name', '');
    }
}
