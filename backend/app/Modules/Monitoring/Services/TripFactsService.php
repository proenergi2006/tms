<?php

namespace App\Modules\Monitoring\Services;

use App\Modules\Monitoring\Models\TripFact;
use Illuminate\Support\Carbon;

/**
 * Fakta per trip untuk dashboard (Customer Experience, Fleet) — diisi dari
 * trip-metrics OSPOD (sinkron Penilaian Driver), satu baris per SPJ.
 */
class TripFactsService
{
    public function __construct(private readonly RouteService $routes) {}

    /** @param array<string, mixed> $trip  satu item /api/tms/trip-metrics */
    public function upsert(array $trip, ?int $branchId): ?TripFact
    {
        if (empty($trip['id_dsd']) || empty($trip['mulai_at'])) {
            return null;
        }

        $f = $trip['facts'] ?? [];
        $t = $f['t'] ?? [];
        $at = fn (?string $v) => $v ? Carbon::parse($v) : null;
        $sop = $trip['sop'] ?? [];

        $origin = $trip['terminal'] ?? null;
        $destination = $trip['tujuan'] ?? ($trip['customer'] ?? null);

        return TripFact::query()->updateOrCreate(['id_dsd' => $trip['id_dsd']], [
            'origin' => $origin, 'destination' => $destination, 'route_id' => $this->routes->match($origin, $destination)?->id,
            'no_spj' => $trip['no_spj'] ?? null, 'nomor_do' => $trip['nomor_do'] ?? null, 'customer' => $trip['customer'] ?? null,
            'branch_id' => $branchId, 'syop_driver_id' => $trip['driver']['syop_driver_id'] ?? null, 'plate' => $trip['kendaraan_plat'] ?? null,
            'capacity_kl' => $trip['kapasitas_kl'] ?? null, 'started_at' => Carbon::parse($trip['mulai_at']),
            'tiba_terminal_at' => $at($t['tiba_terminal'] ?? null), 'selesai_muat_at' => $at($t['selesai_muat'] ?? null),
            'tiba_customer_at' => $at($t['tiba_customer'] ?? null), 'mulai_bongkar_at' => $at($t['mulai_bongkar'] ?? null),
            'selesai_at' => $at($t['selesai'] ?? null), 'sampai_pool_at' => $at($t['sampai_pool'] ?? null),
            'signed_at' => $at($f['signed_at'] ?? null), 'eta_at' => $at($f['eta_at'] ?? null), 'delivered_at' => $at($f['delivered_at'] ?? null),
            'volume_muat_l' => $f['volume_muat_l'] ?? null, 'volume_realisasi_l' => $f['volume_realisasi_l'] ?? null,
            'late_loading' => $sop['terlambat_loading'] ?? null, 'late_arrival' => $sop['terlambat_tiba'] ?? null, 'km' => $trip['km'] ?? 0,
        ]);
    }
}
