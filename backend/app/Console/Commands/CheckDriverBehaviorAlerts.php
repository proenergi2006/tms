<?php

namespace App\Console\Commands;

use App\Modules\FleetMonitoring\Services\FleetMonitoringService;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Sebelumnya semua sinyal perilaku driver (istirahat kurang, rem/gas
 * mendadak, kelelahan mengemudi harian — lihat TmsController di OSPOD)
 * sifatnya "pull" murni: dispatcher harus buka Monitoring Live sendiri dan
 * lihat ikon merahnya. Command ini menutup itu — mengecek posisi live
 * OSPOD secara berkala dan mendorong notifikasi ke Tim Logistik cabang
 * terkait begitu ambang batas terlewati, lewat NotificationService yang
 * sudah ada (pola sama dengan CheckFleetInspectionDue dkk).
 *
 * CATATAN JUJUR: dedup-nya per HARI (notifyRoleOncePerWindow), bukan per
 * kejadian — driver yang terus-menerus insufficient-rest sepanjang hari
 * cuma memicu SATU notifikasi per isu per hari, bukan tiap kali command ini
 * jalan (lihat routes/console.php untuk jadwalnya).
 */
class CheckDriverBehaviorAlerts extends Command
{
    protected $signature = 'pod:check-behavior-alerts {--remind-every=1 : Jarak minimal (hari) antar notifikasi untuk driver+isu yang sama}';

    protected $description = 'Kirim notifikasi ke Tim Logistik untuk driver dengan sinyal perilaku bermasalah dari OSPOD (istirahat kurang, rem/gas mendadak, kelelahan harian)';

    public function handle(NotificationService $notifications, FleetMonitoringService $fleetMonitoring): int
    {
        $positions = $fleetMonitoring->allPositions();

        if ($positions === null) {
            $this->warn('OSPOD tidak bisa dihubungi — dilewati kali ini.');

            return self::SUCCESS;
        }

        $remindEvery = (int) $this->option('remind-every');
        $totalSent = 0;

        foreach ($positions as $position) {
            $driver = $position['driver'] ?? [];
            $syopDriverId = $driver['syop_driver_id'] ?? null;
            $branchId = $driver['branch']['id'] ?? null;

            if ($syopDriverId === null) {
                continue;
            }

            $label = ($driver['nama'] ?? 'Driver').' ('.($driver['no_telepon'] ?? '-').')';

            if (! empty($position['is_insufficient_rest'])) {
                // dedupNeedle HARUS jadi substring $message persis (lihat
                // NotificationService::alreadyNotifiedRecently — dicocokkan
                // pakai LIKE %needle%), makanya $message dibangun MULAI dari
                // $dedupNeedle, bukan kalimat bebas yang kebetulan berbeda.
                $dedupNeedle = "driver #{$syopDriverId} istirahat kurang";
                $totalSent += $notifications->notifyRoleOncePerWindow(
                    'tim_logistik',
                    'pod_behavior_rest',
                    "{$dedupNeedle} — {$label} mulai/sedang berjalan dengan istirahat kurang dari 8 jam sejak shift sebelumnya.",
                    $dedupNeedle,
                    $remindEvery,
                    $branchId,
                );
            }

            if (! empty($position['harsh_driving_events'])) {
                $count = count($position['harsh_driving_events']);
                $dedupNeedle = "driver #{$syopDriverId} rem/gas mendadak";
                $totalSent += $notifications->notifyRoleOncePerWindow(
                    'tim_logistik',
                    'pod_behavior_harsh',
                    "{$dedupNeedle} — {$label} terdeteksi {$count} kejadian.",
                    $dedupNeedle,
                    $remindEvery,
                    $branchId,
                );
            }

            if (! empty($position['is_excessive_driving_today'])) {
                $dedupNeedle = "driver #{$syopDriverId} kelelahan mengemudi harian";
                $totalSent += $notifications->notifyRoleOncePerWindow(
                    'tim_logistik',
                    'pod_behavior_fatigue',
                    "{$dedupNeedle} — {$label} sudah mengemudi lebih dari 8 jam HARI INI (akumulasi lintas beberapa pengiriman).",
                    $dedupNeedle,
                    $remindEvery,
                    $branchId,
                );
            }
        }

        $this->info("Notifikasi terkirim: {$totalSent}.");

        return self::SUCCESS;
    }
}
