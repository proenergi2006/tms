<?php

namespace App\Modules\Monitoring\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Koordinat → alamat lewat Google Geocoding (kunci sama dengan peta; Geocoding API harus diaktifkan).
 * Tanpa kunci atau bila gagal hasilnya null dan layar menampilkan koordinat saja.
 */
class ReverseGeocoder
{
    public function address(?float $lat, ?float $lng): ?string
    {
        $key = (string) config('services.google_maps.key');
        if ($key === '' || $lat === null || $lng === null || ($lat == 0.0 && $lng == 0.0)) {
            return null;
        }
        // Dibulatkan ~11 m supaya titik berdekatan memakai hasil yang sama.
        $at = number_format($lat, 4, '.', '').','.number_format($lng, 4, '.', '');
        $hit = Cache::get("geocode.{$at}");
        if ($hit !== null) {
            return $hit ?: null;
        }

        try {
            $r = Http::timeout(8)->get('https://maps.googleapis.com/maps/api/geocode/json', ['latlng' => $at, 'key' => $key, 'language' => 'id']);
            $address = $r->successful() ? (string) $r->json('results.0.formatted_address', '') : '';
        } catch (Throwable) {
            $address = '';
        }
        // Gagal disimpan sebentar saja, supaya berfungsi begitu API diaktifkan.
        Cache::put("geocode.{$at}", $address, $address === '' ? 600 : 60 * 60 * 24 * 30);

        return $address ?: null;
    }
}
