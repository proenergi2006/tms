<?php

namespace App\Console\Commands;

use App\Modules\FleetMonitoring\Services\FleetMonitoringService;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Sebelumnya widget "Risiko Armada Aktif" (lihat FleetMonitoringService::
 * activeFleetRisks(), dashboard TMS) sifatnya "pull" murni — dispatcher
 * harus buka dashboard sendiri untuk tahu ada driver aktif dengan dokumen
 * kendaraan/SIM kedaluwarsa. Command ini menutup itu, pola sama persis
 * dengan CheckDriverBehaviorAlerts — mengecek FleetMonitoringService secara
 * berkala dan mendorong notifikasi ke Tim Logistik cabang terkait.
 *
 * CATATAN JUJUR: dedup-nya per HARI per driver+isu (notifyRoleOncePerWindow),
 * bukan per kejadian — driver yang terus-menerus jalan dengan dokumen
 * kedaluwarsa sepanjang hari cuma memicu SATU notifikasi per isu per hari,
 * bukan tiap kali command ini jalan.
 */
class CheckActiveFleetRisks extends Command
{
    protected $signature = 'pod:check-active-fleet-risks {--remind-every=1 : Jarak minimal (hari) antar notifikasi untuk driver+isu yang sama}';

    protected $description = 'Kirim notifikasi ke Tim Logistik untuk driver aktif dengan dokumen kendaraan/SIM kedaluwarsa atau akan habis';

    public function handle(NotificationService $notifications, FleetMonitoringService $fleetMonitoring): int
    {
        $risks = $fleetMonitoring->allActiveFleetRisks();

        if ($risks === null) {
            $this->warn('OSPOD tidak bisa dihubungi — dilewati kali ini.');

            return self::SUCCESS;
        }

        $remindEvery = (int) $this->option('remind-every');
        $totalSent = 0;

        foreach ($risks as $risk) {
            $driver = $risk['driver'] ?? [];
            $syopDriverId = $driver['syop_driver_id'] ?? null;
            $branchId = $driver['branch']['id'] ?? null;

            if ($syopDriverId === null) {
                continue;
            }

            $label = ($driver['nama'] ?? 'Driver').' ('.($driver['no_telepon'] ?? '-').')';
            $plate = $risk['kendaraan_plat'] ?? '-';

            foreach ($risk['vehicle_issues'] as $issue) {
                $status = $issue['is_expired'] ? 'sudah kedaluwarsa' : 'akan habis';
                // dedupNeedle HARUS jadi substring $message persis (lihat
                // NotificationService::alreadyNotifiedRecently — dicocokkan
                // pakai LIKE %needle%), makanya $message dibangun MULAI dari
                // $dedupNeedle.
                $dedupNeedle = "driver #{$syopDriverId} dokumen {$issue['doc_type']} kendaraan {$status}";
                $totalSent += $notifications->notifyRoleOncePerWindow(
                    'tim_logistik',
                    'pod_fleet_risk_vehicle',
                    "{$dedupNeedle} — {$label} sedang jalan dengan kendaraan {$plate}, {$issue['doc_type']} {$status} ({$issue['expiry_date']}).",
                    $dedupNeedle,
                    $remindEvery,
                    $branchId,
                );
            }

            if ($risk['license_issue'] !== null) {
                $status = $risk['license_issue']['is_expired'] ? 'sudah kedaluwarsa' : 'akan habis';
                $dedupNeedle = "driver #{$syopDriverId} SIM {$status}";
                $totalSent += $notifications->notifyRoleOncePerWindow(
                    'tim_logistik',
                    'pod_fleet_risk_license',
                    "{$dedupNeedle} — {$label} sedang jalan dengan SIM {$status} ({$risk['license_issue']['expiry_date']}).",
                    $dedupNeedle,
                    $remindEvery,
                    $branchId,
                );
            }
        }

        $this->info("Notifikasi risiko armada aktif terkirim: {$totalSent}.");

        return self::SUCCESS;
    }
}
