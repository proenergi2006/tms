<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\MasterData\Models\Driver;
use App\Modules\Monitoring\Models\DriverUnitSession;
use App\Modules\Monitoring\Models\TripFact;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Mengaitkan event/posisi perangkat ke driver & SPJ (BR-05 BRD): prioritas
 * (1) ID driver dari perangkat, (2) sesi login RFID/face di unit, (3) driver
 * pada SPJ aktif (OSPOD), (4) driver tetap unit dari .env
 * (TELEMATICS_DEFAULT_DRIVERS). (3) dan (4) ditandai "perlu konfirmasi".
 */
class DriverAttributionService
{
    /** @return array{driver_id: int|null, driver_name: string|null, id_dsd: int|null, source: string|null, branch_id: int|null, needs_confirmation: bool} */
    public function resolve(?string $plate, Carbon $at, ?int $deviceDriverId = null): array
    {
        $driverId = null;
        $source = null;

        if ($deviceDriverId) {
            [$driverId, $source] = [$deviceDriverId, 'device'];
        } elseif ($plate) {
            $session = DriverUnitSession::query()->where('plate', $plate)->where('login_at', '<=', $at)
                ->where(fn ($q) => $q->whereNull('logout_at')->orWhere('logout_at', '>=', $at))
                ->orderByDesc('login_at')->first();
            if ($session) {
                [$driverId, $source] = [$session->syop_driver_id, 'session'];
            }
        }

        $idDsd = null;
        if ($plate) {
            $trip = TripFact::query()->where('plate', $plate)->where('started_at', '<=', $at)->orderByDesc('started_at')->limit(5)->get()
                ->first(fn ($t) => ($t->sampai_pool_at ?? $t->selesai_at ?? $t->started_at->copy()->addHours(24))->gte($at));
            if ($trip) {
                $idDsd = $trip->id_dsd;
                if ($driverId === null) {
                    [$driverId, $source] = [$trip->syop_driver_id, 'spj'];
                }
            }
        }

        if ($plate && ($driverId === null || $idDsd === null) && $at->greaterThan(now()->subHours(2))) {
            $live = $this->livePositionFor($plate);
            if ($live) {
                $driverId ??= $live['driver']['syop_driver_id'] ?? null;
                $source ??= $driverId ? 'spj' : null;
                $idDsd ??= $live['id_dsd'] ?? null;
            }
        }

        if ($driverId === null && $plate && ($default = $this->defaultDriverFor($plate))) {
            [$driverId, $source] = [$default, 'default'];
        }

        $driver = $driverId ? Driver::query()->where('syop_driver_id', $driverId)->first(['name', 'branch_id']) : null;

        return [
            'driver_id' => $driverId, 'driver_name' => $driver?->name, 'id_dsd' => $idDsd, 'source' => $source,
            'branch_id' => $driver?->branch_id, 'needs_confirmation' => in_array($source, ['spj', 'default'], true),
        ];
    }

    /** syop_driver_id driver tetap unit ini, dari "PLAT=ID" dipisah koma. */
    private function defaultDriverFor(string $plate): ?int
    {
        foreach (explode(',', (string) config('telematics.default_drivers')) as $pair) {
            [$unit, $id] = array_pad(array_map('trim', explode('=', $pair, 2)), 2, '');
            if (ctype_digit($id) && strcasecmp($unit, $plate) === 0) {
                return (int) $id;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null posisi live OSPOD untuk plat ini (cache 60 dtk; gagal = null). */
    private function livePositionFor(string $plate): ?array
    {
        $all = Cache::remember('monitoring.ospod-live-positions', 60, function () {
            $base = config('services.ospod.base_url');
            $key = config('services.ospod.tms_api_key');
            if (empty($base) || empty($key)) {
                return [];
            }
            try {
                $r = Http::withHeaders(['X-TMS-Api-Key' => $key])->timeout(4)->get(rtrim($base, '/').'/tms/fleet-positions');

                return $r->successful() ? ($r->json('data') ?? []) : [];
            } catch (Throwable) {
                return [];
            }
        });

        return collect($all)->firstWhere('kendaraan_plat', $plate);
    }
}
