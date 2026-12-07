<?php

namespace App\Console\Commands;

use App\Modules\Shipment\Services\ShipmentService;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Tombol darurat/SOS driver — sebelumnya TIDAK ADA cara cepat driver
 * memberi tahu dispatcher saat kecelakaan/mogok/gangguan keamanan di jalan
 * selain menelepon manual. Dijalankan TIAP MENIT (jauh lebih sering dari
 * command alert lain di sini, lihat routes/console.php) karena SOS genting
 * — tapi TETAP bukan push real-time, arsitektur integrasi OSPOD<->TMS di
 * seluruh sistem ini memang selalu TMS-polling-OSPOD (lihat catatan sama di
 * TmsController::sosAlerts OSPOD). Jarak terburuk driver menekan tombol
 * sampai dispatcher dinotifikasi ~1 menit — didokumentasikan jujur di sini,
 * bukan diklaim instan.
 *
 * Dedup per ALERT (bukan per driver+isu seperti behavior alerts) — sama
 * pola dengan CheckFlaggedPhotoAlerts: setiap SOS adalah kejadian diskrit
 * satu kali, begitu satu alert pernah dinotifikasi, tidak pernah diulang
 * untuk alert yang sama.
 */
class CheckSosAlerts extends Command
{
    protected $signature = 'pod:check-sos-alerts';

    protected $description = 'Kirim notifikasi darurat ke Tim Logistik untuk tombol SOS yang ditekan driver';

    private const JENIS_LABELS = [
        'kecelakaan' => 'Kecelakaan',
        'mogok' => 'Kendaraan Mogok',
        'kesehatan' => 'Darurat Kesehatan',
        'keamanan' => 'Gangguan Keamanan',
        'lainnya' => 'Darurat Lainnya',
    ];

    public function handle(NotificationService $notifications, ShipmentService $shipments): int
    {
        $alerts = $shipments->sosAlerts();

        if ($alerts === null) {
            $this->warn('OSPOD tidak bisa dihubungi — dilewati kali ini.');

            return self::SUCCESS;
        }

        $totalSent = 0;

        foreach ($alerts as $alert) {
            $driver = $alert['driver'] ?? [];
            $branchId = $driver['branch']['id'] ?? null;

            if (! isset($alert['id'])) {
                continue;
            }

            $label = ($driver['nama'] ?? 'Driver').' ('.($driver['no_telepon'] ?? '-').')';
            $jenisLabel = self::JENIS_LABELS[$alert['jenis'] ?? ''] ?? ($alert['jenis'] ?? 'SOS');
            $idDsd = $alert['shipment']['id_dsd'] ?? null;
            $shipmentInfo = $idDsd !== null ? " pada shipment #{$idDsd}" : ' (tidak sedang membawa shipment)';
            $lokasi = " — lokasi: https://www.google.com/maps?q={$alert['latitude']},{$alert['longitude']}";
            $note = ! empty($alert['note']) ? " Catatan driver: \"{$alert['note']}\"." : '';

            // dedupNeedle HARUS jadi substring $message persis (lihat
            // NotificationService::alreadyNotifiedRecently — dicocokkan
            // pakai LIKE %needle%), makanya $message dibangun MULAI dari
            // $dedupNeedle.
            $dedupNeedle = "SOS #{$alert['id']} — {$jenisLabel}";
            $totalSent += $notifications->notifyRoleOncePerWindow(
                'tim_logistik',
                'pod_sos_alert',
                "{$dedupNeedle} dari {$label}{$shipmentInfo}.{$note}{$lokasi}",
                $dedupNeedle,
                3650,
                $branchId,
            );
        }

        $this->info("Notifikasi SOS terkirim: {$totalSent}.");

        return self::SUCCESS;
    }
}
