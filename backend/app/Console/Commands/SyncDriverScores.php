<?php

namespace App\Console\Commands;

use App\Modules\DriverScoring\Services\DriverScoringService;
use Illuminate\Console\Command;

/**
 * Tarik metrik trip dari OSPOD & hitung ulang skor driver. Harus rutin:
 * jejak GPS di OSPOD dihapus setelah 14 hari (pod:prune-location-pings),
 * jadi event perilaku harus sudah diambil sebelum itu.
 */
class SyncDriverScores extends Command
{
    protected $signature = 'driver-scoring:sync {--days=14 : Tarik trip yang dimulai dalam N hari terakhir}';

    protected $description = 'Sinkron metrik trip dari OSPOD dan hitung skor driver (BRD Penilaian Driver).';

    public function handle(DriverScoringService $service): int
    {
        $days = max((int) $this->option('days'), 1);
        $result = $service->syncFromOspod(now()->subDays($days)->startOfDay(), now());

        if (! $result['ok']) {
            $this->error('Gagal menarik data dari OSPOD (cek OSPOD_API_BASE_URL/KEY & konektivitas).');

            return self::FAILURE;
        }

        $this->info("Trip diproses: {$result['trips']}, event baru: {$result['events']}.");

        return self::SUCCESS;
    }
}
