<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentikasi server-to-server untuk endpoint yang dikonsumsi OSPOD (repo
 * terpisah, lihat routes/modules/ospod-consumer.php) — API key statis lewat
 * header X-OSPOD-Api-Key, BUKAN Sanctum, karena konsumennya OSPOD sendiri
 * (server ke server), bukan pengguna login. Ini arah KEBALIKAN dari
 * App\Http\Middleware\TmsApiKey di repo OSPOD (yang melindungi endpoint
 * TMS->OSPOD) — sengaja dipisah jadi dua key berbeda supaya rotasi salah
 * satu arah tidak memutus arah yang lain.
 *
 * Fail-closed dengan sengaja: kalau OSPOD_CONSUMER_API_KEY belum diisi di
 * .env, SEMUA request ditolak (bukan malah lewat tanpa proteksi) — supaya
 * lupa mengisi config saat deploy tidak diam-diam membuka endpoint ini ke
 * siapa pun.
 *
 * Mendukung rotasi tanpa downtime lewat OSPOD_CONSUMER_API_KEY_PREVIOUS
 * (opsional), pola sama seperti TmsApiKey di repo OSPOD.
 */
class OspodApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = config('services.ospod_consumer.api_key');
        $previous = config('services.ospod_consumer.previous_api_key');
        $provided = (string) $request->header('X-OSPOD-Api-Key');

        $matchesCurrent = ! empty($configured) && hash_equals((string) $configured, $provided);
        $matchesPrevious = ! empty($previous) && hash_equals((string) $previous, $provided);

        if (! $matchesCurrent && ! $matchesPrevious) {
            abort(401, 'Invalid or missing OSPOD API key.');
        }

        $allowedIps = array_filter(array_map('trim', explode(',', (string) config('services.ospod_consumer.allowed_ips'))));

        if ($allowedIps !== [] && ! in_array($request->ip(), $allowedIps, true)) {
            abort(403, 'This IP address is not allowed to access this endpoint.');
        }

        return $next($request);
    }
}
