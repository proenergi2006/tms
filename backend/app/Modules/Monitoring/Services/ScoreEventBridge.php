<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\DriverScoring\Services\DriverScoringService;
use Illuminate\Support\Carbon;

/**
 * Jembatan event perangkat → Penilaian Driver: menentukan driver/SPJ (lihat
 * DriverAttributionService) lalu memasukkan event lewat DriverScoringService::
 * ingestEvent — jalur SAMA dengan event dari POD PWA.
 */
class ScoreEventBridge
{
    public function __construct(
        private readonly DriverAttributionService $attribution,
        private readonly DriverScoringService $scoring,
    ) {}

    /**
     * @param  array<string, mixed>  $extra  latitude, longitude, speed_kmh, detail
     * @return array{driver_id: int|null, driver_name: string|null, id_dsd: int|null, source: string|null, branch_id: int|null, needs_confirmation: bool}
     */
    public function record(string $source, string $externalId, string $type, ?string $plate, Carbon $at, ?int $deviceDriverId, array $extra = []): array
    {
        $who = $this->attribution->resolve($plate, $at, $deviceDriverId);

        if ($who['driver_id'] !== null) {
            $detail = ($extra['detail'] ?? []) + ['atribusi' => $who['source'], 'perlu_konfirmasi' => $who['needs_confirmation']];
            $created = $this->scoring->ingestEvent($source, $externalId, [
                'syop_driver_id' => $who['driver_id'], 'id_dsd' => $who['id_dsd'], 'plate' => $plate, 'type' => $type,
                'occurred_at' => $at->toIso8601String(), 'latitude' => $extra['latitude'] ?? null, 'longitude' => $extra['longitude'] ?? null,
                'speed_kmh' => $extra['speed_kmh'] ?? null, 'detail' => $detail,
            ], $who['branch_id']);

            if ($created && $who['id_dsd']) {
                $this->scoring->recomputeTrips([(int) $who['id_dsd']]);
            }
        }

        return $who;
    }
}
