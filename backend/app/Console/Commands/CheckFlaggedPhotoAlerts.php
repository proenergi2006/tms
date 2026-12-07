<?php

namespace App\Console\Commands;

use App\Modules\Shipment\Services\ShipmentService;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Sebelumnya foto dengan validasi lokasi kasar gagal (lihat
 * ShipmentController::computeGeofence di OSPOD, lokasi_valid=false) SENYAP
 * TOTAL — cuma terlihat kalau dispatcher kebetulan buka detail shipment itu
 * satu-satu dan lihat badge peringatannya. Command ini menutup itu, sama
 * pola dengan CheckDriverBehaviorAlerts.
 *
 * Dedup di sini per FOTO (bukan per driver+isu seperti behavior alerts) —
 * setiap foto adalah kejadian diskrit satu kali, beda dari sinyal perilaku
 * yang bisa terus-menerus berlangsung (istirahat kurang dsb.), jadi
 * dedupNeedle menyertakan ID foto: begitu satu foto pernah dinotifikasi,
 * TIDAK PERNAH dinotifikasi ulang lagi untuk foto yang sama.
 */
class CheckFlaggedPhotoAlerts extends Command
{
    protected $signature = 'pod:check-photo-location-alerts {--remind-every=1 : Jarak minimal (hari) antar notifikasi untuk foto yang sama (praktiknya tidak pernah terpakai ulang, lihat dedup per foto di atas)}';

    protected $description = 'Kirim notifikasi ke Tim Logistik untuk foto bukti OSPOD yang lokasinya jauh dari tujuan (validasi kasar, bukan geofence enforced)';

    public function handle(NotificationService $notifications, ShipmentService $shipments): int
    {
        $photos = $shipments->flaggedPhotos();

        if ($photos === null) {
            $this->warn('OSPOD tidak bisa dihubungi — dilewati kali ini.');

            return self::SUCCESS;
        }

        $remindEvery = (int) $this->option('remind-every');
        $totalSent = 0;

        foreach ($photos as $photo) {
            $driver = $photo['driver'] ?? [];
            $syopDriverId = $driver['syop_driver_id'] ?? null;
            $branchId = $driver['branch']['id'] ?? null;
            $shipment = $photo['shipment'] ?? [];

            if ($syopDriverId === null || ! isset($photo['id'])) {
                continue;
            }

            $label = ($driver['nama'] ?? 'Driver').' ('.($driver['no_telepon'] ?? '-').')';
            $idDsd = $shipment['id_dsd'] ?? '-';
            $jenisFoto = $photo['jenis_foto'] ?? 'foto';
            $jarak = $photo['jarak_dari_tujuan_meter'] !== null
                ? ' ~'.round($photo['jarak_dari_tujuan_meter']).' m dari lokasi tujuan'
                : '';

            // dedupNeedle HARUS jadi substring $message persis (lihat
            // NotificationService::alreadyNotifiedRecently — dicocokkan
            // pakai LIKE %needle%), makanya $message dibangun MULAI dari
            // $dedupNeedle.
            $dedupNeedle = "foto #{$photo['id']} lokasi jauh dari tujuan";
            $totalSent += $notifications->notifyRoleOncePerWindow(
                'tim_logistik',
                'pod_photo_location',
                "{$dedupNeedle} — {$label} mengambil foto {$jenisFoto} pada shipment #{$idDsd}{$jarak} (validasi lokasi kasar berbasis GPS, cek manual dianjurkan).",
                $dedupNeedle,
                $remindEvery,
                $branchId,
            );
        }

        $this->info("Notifikasi terkirim: {$totalSent}.");

        return self::SUCCESS;
    }
}
