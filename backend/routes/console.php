<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sinkronisasi armada & driver dari SYOP native untuk seluruh cabang — tidak
// lagi murni manual (lihat SyncSyopMasterData). Dijalankan tiap jam supaya
// data yang dilihat SA saat membuat pengajuan tidak pernah lebih dari
// beberapa saat basi dibanding SYOP, tanpa membebani DB SYOP terlalu sering.
Schedule::command('syop:sync-master-data')->hourly();

// FR-17 — notifikasi legalitas armada mendekati jatuh tempo (Architecture
// Document Bagian 4.5). Dijalankan pagi hari agar Tim Logistik punya waktu
// menindaklanjuti sebelum jam operasional.
Schedule::command('notifications:check-legal-expiry')->dailyAt('07:00');

// Inspeksi rutin armada wajib tiap 2 minggu (baik rusak atau tidak) — lihat
// CheckFleetInspectionDue.
Schedule::command('fleets:check-inspection-due')->dailyAt('07:15');

// Servis berkala berdasar km/jam operasi/waktu — lihat CheckFleetServiceDue.
Schedule::command('fleets:check-service-due')->dailyAt('07:20');

// Stok sparepart di bawah ambang minimum — lihat CheckSparepartLowStock.
Schedule::command('spareparts:check-low-stock')->dailyAt('07:25');

// Manajemen ban & komponen major (aki, oli, rem) — lihat CheckFleetComponentDue.
Schedule::command('fleets:check-component-due')->dailyAt('07:30');

// Sinyal perilaku driver dari OSPOD (istirahat kurang/rem-gas mendadak/
// kelelahan harian) — lihat CheckDriverBehaviorAlerts. Lebih sering dari
// pengecekan harian lain di atas (bukan sekadar "jatuh tempo administratif"
// tapi risiko keselamatan yang sedang berlangsung SAAT INI), tapi dedup
// harian di dalam command tetap mencegah notifikasi berulang tiap 30 menit
// untuk isu yang sama.
// Skor driver — tarik metrik trip OSPOD tiap jam (jejak GPS OSPOD dihapus >14 hari).
Schedule::command('driver-scoring:sync')->hourly();

// Monitoring Center: alert berkala + tarik data vendor (bila dikonfigurasi) + rekonsiliasi harian 02:00.
Schedule::command('monitoring:evaluate')->everyFiveMinutes();
Schedule::command('telematics:pull')->everyFiveMinutes();
Schedule::command('telematics:pull --minutes=1440')->dailyAt('02:00');
// Odometer harian McEasy: nilai kemarin sudah final. Jalan sebelum pengecekan servis (07:20).
Schedule::command('telematics:pull-odometer')->dailyAt('03:00');

Schedule::command('pod:check-behavior-alerts')->everyThirtyMinutes();

// Driver aktif dengan dokumen kendaraan/SIM kedaluwarsa atau akan habis —
// lihat CheckActiveFleetRisks. Jadwal sama dengan alert perilaku (risiko
// keselamatan/kepatuhan yang sedang berlangsung, bukan administratif murni).
Schedule::command('pod:check-active-fleet-risks')->everyThirtyMinutes();

// Foto bukti OSPOD dengan validasi lokasi kasar gagal (lihat
// CheckFlaggedPhotoAlerts) — dedup per foto (bukan per hari) membuat
// frekuensi di sini tidak terlalu krusial, tapi disamakan dengan alert
// perilaku supaya dispatcher tidak menunggu lama untuk tahu.
Schedule::command('pod:check-photo-location-alerts')->everyThirtyMinutes();

// Kesehatan integrasi OSPOD itu sendiri (lihat CheckOspodIntegrationHealth)
// — sebelumnya kalau OSPOD mati berkepanjangan, SEMUA command di atas
// diam-diam berhenti bekerja tanpa ada yang diberi tahu. Independen dari
// ketiga command lain (probe konektivitas sendiri), jadwal sama supaya
// gangguan terdeteksi secepat sinyal operasional lain di atas.
Schedule::command('pod:check-ospod-health')->everyThirtyMinutes();

// Tombol darurat/SOS driver (lihat CheckSosAlerts) — tiap MENIT, jauh lebih
// sering dari alert lain di atas karena ini genting (kecelakaan/mogok/
// gangguan keamanan yang SEDANG terjadi), bukan sekadar sinyal administratif
// atau perilaku berkelanjutan. Tetap bukan push real-time (lihat catatan
// jujur di command itu sendiri) — jarak terburuk ~1 menit.
Schedule::command('pod:check-sos-alerts')->everyMinute();
