<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Jam dari OSPOD (mis. "2026-12-12T16:34:57+07:00") ke zona aplikasi sebelum disimpan.
 * Tanpa konversi, Eloquent menyimpan angka jam WIB apa adanya ke kolom yang dibaca sebagai UTC.
 */
class OspodTime
{
    /** Zona waktu lokal operasional; juga dipakai untuk teks tanpa offset. */
    public static function zone(): string
    {
        return config('services.ospod.timezone', 'Asia/Jakarta');
    }

    public static function parse(?string $value): ?Carbon
    {
        return $value ? Carbon::parse($value, self::zone())->setTimezone(config('app.timezone')) : null;
    }
}
