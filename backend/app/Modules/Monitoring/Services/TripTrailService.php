<?php

namespace App\Modules\Monitoring\Services;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Riwayat perjalanan (jalur) unit dari McEasy: GET /trips/{plat}/detail mengembalikan titik posisi
 * (lat/lng, kecepatan, waktu, status mesin) di rentang waktu. Titik diratakan supaya ringan dikirim ke peta.
 */
class TripTrailService
{
    public const MAX_POINTS = 1500;

    public const MAX_HOURS = 48;

    /** @return array<int, string> Plat armada yang boleh dilihat user. */
    public function units(User $user): array
    {
        return Fleet::query()->whereNotNull('plate_number')
            ->when($user->isBranchScoped(), fn ($q) => $q->where('branch_id', $user->branch_id))
            ->orderBy('plate_number')->pluck('plate_number')->all();
    }

    /**
     * @return array{points: array<int, array<string, mixed>>, stats: array<string, mixed>, available: bool}
     */
    public function trail(User $user, string $plate, Carbon $start, Carbon $end): array
    {
        $fleet = Fleet::query()->where('plate_number', $plate)->first();
        abort_if($user->isBranchScoped() && (! $fleet || (int) $fleet->branch_id !== (int) $user->branch_id), 403, 'Unit ini bukan milik cabang Anda.');
        abort_if($start->diffInHours($end) > self::MAX_HOURS, 422, 'Rentang waktu maksimal '.self::MAX_HOURS.' jam.');

        $config = (array) config('telematics.vendors.mceasy');
        if (empty($config['token']) || empty($config['base_url'])) {
            return ['points' => [], 'stats' => $this->stats([]), 'available' => false];
        }

        try {
            $response = Http::withToken((string) $config['token'])->acceptJson()->timeout(45)
                ->get(rtrim((string) $config['base_url'], '/').'/trips/'.rawurlencode($plate).'/detail', [
                    // McEasy: ISO dalam UTC.
                    'startDate' => $start->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s.000\Z'),
                    'endDate' => $end->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s.000\Z'),
                ]);
        } catch (Throwable $e) {
            Log::warning('McEasy: gagal mengambil riwayat perjalanan.', ['exception' => $e->getMessage()]);

            return ['points' => [], 'stats' => $this->stats([]), 'available' => false];
        }
        if (! $response->successful()) {
            Log::warning('McEasy: riwayat perjalanan ditolak.', ['status' => $response->status(), 'message' => $response->json('message')]);

            return ['points' => [], 'stats' => $this->stats([]), 'available' => false];
        }

        $points = [];
        foreach ((array) $response->json('data') as $row) {
            if (! is_array($row) || ! isset($row['latitude'], $row['longitude']) || ! (float) $row['latitude'] || ! (float) $row['longitude']) {
                continue;
            }
            $time = $row['lastPacket'] ?? $row['sentOn'] ?? null;
            try {
                $at = $time ? Carbon::parse($time) : null;
            } catch (Throwable) {
                $at = null;
            }
            $points[] = [
                'lat' => round((float) $row['latitude'], 6), 'lng' => round((float) $row['longitude'], 6),
                'speed' => isset($row['speed']) ? round((float) $row['speed'], 1) : null,
                'time' => $at?->setTimezone(config('app.timezone'))->toIso8601String(),
                'engine_on' => isset($row['engineOn']) ? (bool) $row['engineOn'] : null,
                'motion' => $row['motionStatus'] ?? null,
                'address' => $row['address'] ?? null,
            ];
        }
        usort($points, fn ($a, $b) => strcmp((string) $a['time'], (string) $b['time']));

        return ['points' => $this->sample($points), 'stats' => $this->stats($points), 'available' => true];
    }

    /** Ambil titik merata sampai MAX_POINTS; titik awal dan akhir selalu ikut. */
    private function sample(array $points): array
    {
        $n = count($points);
        if ($n <= self::MAX_POINTS) {
            return $points;
        }
        $out = [];
        $step = ($n - 1) / (self::MAX_POINTS - 1);
        for ($i = 0; $i < self::MAX_POINTS; $i++) {
            $out[] = $points[(int) round($i * $step)];
        }

        return $out;
    }

    /** @return array{count: int, distance_km: float, max_speed: float|null, started_at: string|null, ended_at: string|null, duration_minutes: int|null} */
    private function stats(array $points): array
    {
        $km = 0.0;
        $max = null;
        for ($i = 0, $n = count($points); $i < $n; $i++) {
            $max = max($max ?? 0, (float) ($points[$i]['speed'] ?? 0));
            if ($i > 0) {
                $km += $this->haversine($points[$i - 1], $points[$i]);
            }
        }
        $first = $points[0]['time'] ?? null;
        $last = $points[count($points) - 1]['time'] ?? null;

        return [
            'count' => count($points), 'distance_km' => round($km, 1), 'max_speed' => $max,
            'started_at' => $first, 'ended_at' => $last,
            'duration_minutes' => $first && $last ? (int) Carbon::parse($first)->diffInMinutes(Carbon::parse($last)) : null,
        ];
    }

    private function haversine(array $a, array $b): float
    {
        $r = 6371.0;
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLng = deg2rad($b['lng'] - $a['lng']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLng / 2) ** 2;
        $d = 2 * $r * asin(min(1, sqrt($h)));

        // Loncatan GPS tak masuk akal (>50 km antar dua titik) tidak dihitung.
        return $d > 50 ? 0.0 : $d;
    }
}
