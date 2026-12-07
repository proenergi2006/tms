<?php

namespace App\Console\Commands;

use App\Modules\FleetMonitoring\Services\FleetMonitoringService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Sebelumnya kalau OSPOD tidak bisa dihubungi berkepanjangan, SELURUH alert
 * yang bergantung padanya (CheckDriverBehaviorAlerts, CheckFlaggedPhotoAlerts,
 * fitur Monitoring Live, modul Pengiriman) diam-diam berhenti bekerja —
 * command lain cuma log::warning lalu skip, tidak ada yang benar-benar
 * diberi tahu. Command ini secara independen mengecek konektivitas OSPOD
 * tiap jadwal jalan, dan mendorong notifikasi ke admin_sistem/admin_it_ga
 * (role teknis, BUKAN tim_logistik yang menerima alert operasional) kalau
 * gangguannya sudah berturut-turut melewati FAILURE_THRESHOLD — jadi bukan
 * satu kali gagal langsung heboh (bisa saja cuma jeda jaringan sesaat).
 *
 * State (jumlah kegagalan berturut-turut, status "sedang mengalert") DISIMPAN
 * DI CACHE (bukan tabel baru) — murni state operasional sementara, hilang
 * kalau cache di-flush TIDAK apa-apa (paling buruk mulai hitung ulang dari 0,
 * bukan kehilangan data bisnis).
 */
class CheckOspodIntegrationHealth extends Command
{
    protected $signature = 'pod:check-ospod-health';

    protected $description = 'Deteksi & beri tahu admin_sistem/admin_it_ga kalau integrasi OSPOD terputus berkepanjangan';

    /**
     * Jumlah kegagalan BERTURUT-TURUT (tiap percobaan berjarak sesuai
     * jadwal command ini, lihat routes/console.php) sebelum benar-benar
     * mengirim notifikasi — angka 3 sekadar tebakan awal supaya satu jeda
     * jaringan sesaat tidak langsung membangunkan admin_sistem tengah malam.
     */
    private const FAILURE_THRESHOLD = 3;

    private const CACHE_KEY_FAILURES = 'ospod_health_consecutive_failures';

    private const CACHE_KEY_ALERTING = 'ospod_health_currently_alerting';

    public function handle(NotificationService $notifications, FleetMonitoringService $fleetMonitoring): int
    {
        // allPositions() null berarti OSPOD tidak bisa dihubungi/error — beda
        // dari array kosong yang berarti "berhasil terhubung, memang tidak
        // ada driver aktif" (lihat FleetMonitoringService::fetchFromOspod).
        $reachable = $fleetMonitoring->allPositions() !== null;

        if ($reachable) {
            $this->handleReachable($notifications);

            return self::SUCCESS;
        }

        $this->handleUnreachable($notifications);

        return self::SUCCESS;
    }

    private function handleReachable(NotificationService $notifications): void
    {
        $wasAlerting = Cache::get(self::CACHE_KEY_ALERTING, false);
        Cache::forget(self::CACHE_KEY_FAILURES);
        Cache::forget(self::CACHE_KEY_ALERTING);

        if (! $wasAlerting) {
            return;
        }

        // Notifikasi "sudah pulih" — supaya admin_sistem/admin_it_ga tidak
        // perlu terus-menerus cek manual apakah gangguannya masih berlanjut
        // sejak notifikasi "terputus" terakhir.
        $dedupNeedle = 'OSPOD kembali terhubung';
        $message = "{$dedupNeedle} setelah sempat tidak bisa dihubungi.";
        $notifications->notifyRoleOncePerWindow('admin_sistem', 'ospod_integration_recovered', $message, $dedupNeedle, 1, null);
        $notifications->notifyRoleOncePerWindow('admin_it_ga', 'ospod_integration_recovered', $message, $dedupNeedle, 1, null);
    }

    private function handleUnreachable(NotificationService $notifications): void
    {
        $failures = (int) Cache::get(self::CACHE_KEY_FAILURES, 0) + 1;
        Cache::put(self::CACHE_KEY_FAILURES, $failures);

        if ($failures < self::FAILURE_THRESHOLD) {
            $threshold = self::FAILURE_THRESHOLD;
            $this->warn("OSPOD tidak bisa dihubungi ({$failures}x berturut-turut, belum melewati ambang {$threshold}).");

            return;
        }

        Cache::put(self::CACHE_KEY_ALERTING, true);

        $dedupNeedle = 'OSPOD tidak bisa dihubungi';
        $message = "{$dedupNeedle} — sudah {$failures}x percobaan berturut-turut gagal. Alert perilaku driver, alert foto lokasi, Monitoring Live, dan modul Pengiriman TIDAK berfungsi selama ini.";
        $notifications->notifyRoleOncePerWindow('admin_sistem', 'ospod_integration_down', $message, $dedupNeedle, 1, null);
        $notifications->notifyRoleOncePerWindow('admin_it_ga', 'ospod_integration_down', $message, $dedupNeedle, 1, null);

        $this->error($message);
    }
}
