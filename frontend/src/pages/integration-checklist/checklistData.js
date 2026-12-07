// Ceklis data untuk tim integrasi (POC instalasi alat telematika / McEasy).
// Disusun dari apa yang SUNGGUH dibaca sistem: skema payload di
// TelematicsIngestService, katalog EventCatalog, tabel monitoring, ambang
// alert (SettingsService) dan kolom yang dipakai dashboard/skor.
// Item: { id, name, field, detail, usedBy, priority, verify }
//   priority: 'must' (tanpa ini fitur mati) | 'should' (fitur berkurang) | 'nice' (pelengkap)

export const PRIORITY = {
  must: { label: 'Wajib', color: 'error' },
  should: { label: 'Penting', color: 'warning' },
  nice: { label: 'Opsional', color: 'info' },
}

const i = (id, name, field, detail, usedBy, priority, verify) => ({ id, name, field, detail, usedBy, priority, verify })

export const SECTIONS = [
  {
    id: 'identity',
    icon: 'mdi-identifier',
    title: '1. Identitas & pemetaan (kunci penghubung)',
    desc: 'Semua data alat dihubungkan ke trip lewat plat nomor. Bila pemetaan ini salah, data masuk tetapi tidak muncul di dashboard.',
    items: [
      i('plate', 'Plat nomor tiap unit terpasang', 'plate', 'Harus sama persis dengan Master Armada TMS (fleets.plate_number), termasuk spasi dan huruf besar. Minta daftar unit terpasang dari vendor lalu cocokkan satu per satu.', 'Semua dashboard, Control Tower, skor driver, trip', 'must', 'Master Armada: plat ada; Monitoring Live: unit muncul'),
      i('device', 'ID perangkat unik per unit', 'device_id', 'Satu unit boleh punya lebih dari satu alat (MDVR + GPS), tetapi device_id tiap alat harus tetap dan tidak berganti.', 'Status online/offline, kamera live, intercom', 'must', 'Tabel telematics_devices terisi, kolom last_seen_at bergerak'),
      i('installed', 'Tanggal pasang alat', 'installed_at', 'Untuk membedakan "alat belum terpasang" dari "alat rusak/offline".', 'Alert device offline, laporan kesiapan POC', 'nice', 'Daftar unit POC + tanggal pasang'),
      i('driver-map', 'Pemetaan ID driver di alat → ID driver SYOP', 'driver_id (syop_driver_id)', 'Kartu RFID / wajah / nomor driver di alat harus dipetakan ke ID driver SYOP. Tanpa ini event tidak bisa dinilai ke driver yang benar.', 'Skor driver, atribusi alert, driver_unit_sessions', 'must', 'Satu driver login di alat → muncul di sesi driver-unit dengan nama benar'),
      i('clock', 'Jam alat sinkron (zona waktu jelas)', 'time (ISO 8601 + offset)', 'Kirim waktu ISO 8601 dengan offset zona (mis. 2026-11-30T08:15:00+07:00). Selisih jam webhook dengan server maksimal 300 detik, kalau lebih ditolak.', 'Seluruh urutan kejadian, ETA, deteksi stop/idle', 'must', 'Tidak ada penolakan "timestamp di luar jendela" di log'),
    ],
  },
  {
    id: 'access',
    icon: 'mdi-key-chain',
    title: '2. Akses & koneksi dari vendor',
    desc: 'Rahasia hanya masuk .env server TMS, tidak dikirim lewat chat atau email.',
    items: [
      i('secret', 'Secret HMAC webhook', 'TELEMATICS_<VENDOR>_SECRET', 'Dipakai menandatangani X-Signature = sha256(HMAC(secret, timestamp + "." + body)). Disepakati dua pihak, diisi sendiri di .env.', 'Jalur push (webhook)', 'must', 'POST uji ke /telematics/webhook/{vendor} → 200, bukan 401'),
      i('pull-api', 'API tarik (REST) bila vendor tidak bisa push', 'BASE_URL + TOKEN', 'Dokumentasi endpoint, autentikasi, batas laju, dan contoh respons. Dipakai telematics:pull tiap 5 menit.', 'Jalur pull + sinkron harian 02.00', 'should', 'Perintah telematics:pull berjalan tanpa error'),
      i('live-url', 'Pola URL kamera live', 'TELEMATICS_<VENDOR>_LIVE_URL (+ LIVE_TYPE)', 'Format HLS/MP4/iframe dengan placeholder {device_id}/{channel}. Pastikan bisa diputar browser (RTSP murni tidak bisa), HTTPS, dan CORS terbuka untuk domain TMS.', 'Kamera Live, klip alert', 'should', 'Detail Pengiriman → Kamera Live memutar gambar'),
      i('intercom', 'Gerbang intercom / suara ke speaker kabin', 'INTERCOM_URL + INTERCOM_FORMAT + VOICE', 'Format audio yang diterima alat (browser mengirim webm/opus; banyak MDVR butuh PCM 8 kHz atau JT1078, perlu gateway konversi) dan cara kirim pesan TTS.', 'Intercom control tower', 'nice', 'Tombol tahan-bicara terdengar di kabin'),
      i('ip-allow', 'IP/hosts vendor & akses jaringan', '—', 'Daftar IP asal webhook (untuk firewall) dan pastikan TMS dapat dijangkau dari server vendor (HTTPS, sertifikat valid).', 'Semua jalur masuk', 'must', 'Webhook dari server vendor tiba (bukan hanya dari laptop tim)'),
    ],
  },
  {
    id: 'position',
    icon: 'mdi-map-marker-path',
    title: '3. Posisi & status kendaraan  (kind: position)',
    desc: 'Dasar peta, Control Tower, ETA, stop/idle, dan deviasi rute. Frekuensi disarankan 15–60 detik saat bergerak.',
    items: [
      i('pos-latlng', 'Koordinat', 'lat, lng', 'Derajat desimal WGS84, 5–7 digit di belakang koma.', 'Peta, geofence, ETA, rute baku', 'must', 'Titik muncul di Monitoring Live pada lokasi yang benar'),
      i('pos-speed', 'Kecepatan', 'speed (km/jam)', 'Dari GPS atau CANbus, satuan km/jam bukan knot atau m/s.', 'Alert overspeed/ngebut, skor, stop/idle', 'must', 'Kecepatan di tooltip peta wajar dibanding speedometer'),
      i('pos-ign', 'Status mesin (ignition)', 'ignition (true/false)', 'Pembeda "berhenti" dan "idle (mesin hidup, diam)".', 'Idle > 15 menit, jam kerja, stop tak terjadwal', 'must', 'Unit parkir mati tidak dihitung idle'),
      i('pos-head', 'Arah (heading)', 'heading (0–359)', 'Untuk ikon panah di peta.', 'Peta', 'nice', 'Ikon berputar sesuai arah'),
      i('pos-driver', 'Driver yang sedang login', 'driver_id', 'Sertakan di tiap posisi bila alat tahu siapa pengemudinya.', 'Atribusi otomatis', 'should', 'Alert menampilkan nama driver, bukan "belum terkonfirmasi"'),
      i('pos-freq', 'Frekuensi & keandalan kirim', 'interval, buffer offline', 'Berapa detik sekali, dan apakah data yang tertahan saat tanpa sinyal dikirim ulang (urut waktu, id unik).', 'Kelengkapan jejak, alert offline (ambang 30 menit)', 'should', 'Tidak ada lubang jejak > 5 menit saat jalan'),
    ],
  },
  {
    id: 'fuel',
    icon: 'mdi-gas-station',
    title: '4. BBM, odometer & mesin  (kind: fuel)',
    desc: 'Untuk konsumsi per rute (km/L), deteksi penyedotan BBM, dan jam mesin.',
    items: [
      i('fuel-level', 'Level BBM tangki', 'level_liters', 'Dalam liter (bukan persen), sudah dikalibrasi per tangki. Penurunan > 30 L dalam 10 menit memicu alert penyedotan.', 'Alert BBM turun mendadak, konsumsi', 'must', 'Level naik saat isi, turun halus saat jalan'),
      i('fuel-odo', 'Odometer', 'odometer_km', 'Kilometer kumulatif unit (bukan trip meter).', 'Konsumsi km/L, servis berkala', 'should', 'Selisih odometer ≈ jarak GPS'),
      i('fuel-rpm', 'RPM mesin', 'rpm', 'Dari CANbus bila tersedia.', 'Analisis gaya mengemudi', 'nice', 'Nilai terisi saat mesin hidup'),
      i('fuel-hours', 'Jam mesin', 'engine_hours', 'Kumulatif jam mesin.', 'Servis berkala, utilisasi', 'nice', 'Bertambah hanya saat mesin hidup'),
    ],
  },
  {
    id: 'events',
    icon: 'mdi-alert-decagram',
    title: '5. Event keselamatan  (kind: event)',
    desc: 'Tiap event wajib punya id unik (untuk mencegah dobel), kode, waktu, plat. Kode vendor yang namanya beda dipetakan ke kode kanonik lewat tabel telematics_event_maps (diisi tim backend, belum ada layar pengaturannya).',
    items: [
      i('ev-dms', 'DMS: mengantuk (L1, L2), menguap, HP, merokok, sabuk, distraksi', 'code: dms_fatigue_l1 | dms_fatigue_l2 | dms_yawn | dms_phone | dms_smoking | dms_seatbelt | dms_distraction', 'Sertakan level/tingkat keyakinan di detail. Mengantuk L2 dan HP = alert kritis, dihitung ke skor.', 'Alert, Driver Safety, skor driver', 'must', 'Event DMS muncul di Antrian Alert dengan klip video'),
      i('ev-cam', 'Kamera kabin ditutup / mati', 'code: camera_blocked (atau kind health, camera_status: blocked)', 'Dikirim saat terdeteksi dan saat pulih (camera_status ok).', 'Alert kritis, kesehatan perangkat', 'must', 'Tutup lensa → alert muncul; buka → tertutup otomatis'),
      i('ev-adas', 'ADAS: tabrakan depan, keluar jalur, jarak aman', 'code: adas_forward_collision | adas_lane_departure | adas_headway', 'Tabrakan depan = alert tinggi; dua lainnya hanya masuk skor.', 'Driver Safety, skor', 'should', 'Event masuk dan terhitung di skor'),
      i('ev-harsh', 'Manuver kasar: rem, gas, belok', 'code: harsh_braking | harsh_acceleration | harsh_cornering', 'Ambang g-force diatur di sisi alat, dokumentasikan nilainya.', 'Skor driver', 'should', 'Event muncul pada tinjauan skor'),
      i('ev-speed', 'Overspeed & idle lama', 'code: overspeed | idle_long', 'Batas kecepatan yang dipakai (per jalan/area atau tetap), dan jeda idle sebelum event.', 'Skor, alert ngebut', 'should', 'Sesuai batas kebijakan perusahaan'),
      i('ev-fuelstd', 'BBM di atas standar', 'code: fuel_over_standard', 'Bila alat menghitungnya sendiri; bila tidak, TMS menghitung dari data fuel.', 'Fleet, skor', 'nice', '—'),
      i('ev-fuel-sec', 'Aktivitas BBM: man hole & bottom loading', 'code: manhole_open | bottom_loading (+ lat, lng)', 'Wajib ada koordinat. TMS menilai pelanggaran bila di luar geofence resmi (pool/depot/terminal/customer).', 'Alert kritis anti-penyelewengan', 'must', 'Buka man hole di luar lokasi → alert; di terminal → tidak'),
      i('ev-sos', 'Tombol SOS', 'code: sos', 'Kritis, tidak mengurangi skor driver. Pastikan latensi rendah.', 'Alert kritis + notifikasi Telegram/WA', 'must', 'Tekan tombol → alert < 1 menit'),
      i('ev-fields', 'Kelengkapan tiap event', 'id, time, plate, code, lat, lng, speed, driver_id, video_url, detail{}', 'video_url = klip kejadian (MP4/HLS) yang bisa dibuka dari browser; detail bebas (level, confidence, snapshot).', 'Dialog alert, bukti banding driver', 'must', 'Klip bisa diputar dari dialog alert'),
      i('ev-map', 'Daftar seluruh kode event vendor + artinya', 'telematics_event_maps (vendor_code → tipe, level, severity)', 'Minta tabel kode lengkap dari vendor. Kode yang tidak dikenal ditolak (error "kode event tidak dikenal"), jadi petakan sebelum go-live.', 'Semua event', 'must', 'Kolom error di telematics_raw_events kosong'),
    ],
  },
  {
    id: 'session',
    icon: 'mdi-card-account-details',
    title: '6. Login driver ke unit  (kind: session)',
    desc: 'Menjawab "siapa yang mengemudikan unit ini sekarang". Dasar atribusi skor dan alert tanpa login.',
    items: [
      i('ses-login', 'Kejadian login & logout driver', 'action (login|logout), driver_id, source (rfid|face|override), time', 'Dikirim saat kartu/wajah ditempel dan saat keluar.', 'Atribusi driver, alert "unit jalan tanpa login"', 'must', 'driver_unit_sessions bertambah, logout menutup sesi'),
      i('ses-nologin', 'Aturan unit jalan tanpa login', '—', 'Kesepakatan: alat mengizinkan unit jalan tanpa login? Bila ya, TMS yang mengangkat alert.', 'Kepatuhan', 'should', 'Jalan tanpa login → alert muncul'),
    ],
  },
  {
    id: 'trip',
    icon: 'mdi-road-variant',
    title: '7. Ringkasan trip dari alat  (kind: trip)',
    desc: 'Pembanding independen terhadap data PWA/SYOP (jarak, BBM, idle).',
    items: [
      i('trip-time', 'Awal & akhir perjalanan', 'start, end', 'Per perjalanan (mesin hidup → mati atau sesuai aturan vendor). Dicocokkan otomatis ke trip TMS lewat plat + jam mulai (trip TMS mulai 3 jam sebelum s.d. 1 jam sesudah awal perjalanan alat).', 'Penautan trip, trip_telematics', 'must', 'Kolom id_dsd di trip_telematics terisi'),
      i('trip-dist', 'Jarak tempuh', 'distance_km', 'Km dari alat; dibandingkan ke jarak rute baku untuk deviasi.', 'Deviasi rute, konsumsi', 'should', 'Selisih dengan km di trip_facts wajar'),
      i('trip-fuel', 'BBM terpakai', 'fuel_liters', 'Liter terpakai selama trip.', 'Konsumsi km/L', 'should', 'Dibanding baseline per kapasitas'),
      i('trip-idle', 'Menit idle & kecepatan maksimum', 'idle_minutes, max_speed', 'Dihitung alat.', 'Fleet, Driver Safety', 'nice', '—'),
    ],
  },
  {
    id: 'health',
    icon: 'mdi-heart-pulse',
    title: '8. Kesehatan perangkat  (kind: health)',
    desc: 'Agar tim tahu alat rusak sebelum driver komplain.',
    items: [
      i('health-cam', 'Status kamera', 'camera_status: ok | blocked | fault', 'Dikirim berkala (mis. tiap 5–10 menit) walau tidak ada masalah.', 'Alert kamera, daftar kesiapan', 'must', 'Status per unit di telematics_devices.camera_status'),
      i('health-seen', 'Detak (heartbeat) alat', 'time pada tiap kiriman', 'Device dianggap offline bila tidak terlihat > 30 menit (bisa diubah di Pengaturan). Alat tanpa data posisi pun harus mengirim heartbeat.', 'Alert device offline (naik ke kritis setelah 4× ambang)', 'must', 'Cabut daya alat → alert offline muncul'),
      i('health-gps', 'Kualitas GPS & sinyal', 'satelit, HDOP, sinyal GSM (detail)', 'Untuk diagnosa jejak melompat.', 'Diagnosa POC', 'nice', '—'),
    ],
  },
  {
    id: 'geo',
    icon: 'mdi-map-marker-radius',
    title: '9. Data acuan dari sisi TMS/SYOP (disiapkan perusahaan)',
    desc: 'Bukan dari vendor, tetapi tanpa ini alert alat tidak bisa dinilai benar. Isi lewat menu Pengaturan Monitoring.',
    items: [
      i('geo-fence', 'Geofence resmi', 'geofences (nama, tipe, lat, lng, radius)', 'Pool, depot, terminal, customer, site, rest area. Menentukan sah/tidaknya man hole dan bottom loading, serta tahap trip.', 'Alert BBM, tahap trip, Control Tower', 'must', 'Pengaturan Monitoring → tab Geofence; titik terminal tiap cabang terisi'),
      i('geo-route', 'Rute baku & toleransi', 'monitoring/routes', 'Jarak baku asal→tujuan agar deviasi dan baseline BBM per rute dapat dihitung.', 'Deviasi rute, konsumsi', 'should', 'Pengaturan Monitoring → tab Rute'),
      i('geo-thr', 'Ambang kebijakan', 'stop 20 mnt · idle 15 mnt · istirahat 15 mnt · berkendara beruntun 4 jam · BBM turun 30 L/10 mnt · offline 30 mnt · ETA telat 30 mnt', 'Konfirmasi tiap angka dengan manajemen sebelum POC; nilai di atas adalah usulan awal.', 'Alert', 'should', 'Pengaturan Monitoring → tab Target (ambang)'),
      i('geo-sla', 'SLA & target', 'alert_sla_minutes, targets', 'Waktu respons alert per tingkat dan target dashboard.', 'Antrian alert, KPI', 'should', 'Pengaturan Monitoring → tab Target'),
      i('geo-notify', 'Tujuan notifikasi', 'Telegram chat id / nomor WhatsApp per cabang', 'Siapa menerima alert kritis dan eskalasi.', 'Notifikasi', 'should', 'Tombol "Tes kirim" diterima'),
      i('geo-priv', 'Persetujuan kamera pengemudi', '—', 'Kebijakan privasi dan persetujuan driver sebelum kamera kabin dan DMS aktif.', 'Kepatuhan', 'must', 'Dokumen persetujuan ada'),
    ],
  },
  {
    id: 'accept',
    icon: 'mdi-clipboard-check',
    title: '10. Uji penerimaan POC (satu unit dulu)',
    desc: 'Urutan uji sederhana untuk membuktikan data benar-benar sampai dan terbaca.',
    items: [
      i('acc-1', 'Kirim satu posisi uji', '—', 'Unit terlihat di Monitoring Live dengan koordinat benar.', '', 'must', ''),
      i('acc-2', 'Jalan 15–30 menit', '—', 'Jejak mulus, kecepatan wajar, status mesin berubah saat berhenti.', '', 'must', ''),
      i('acc-3', 'Pancing satu event DMS & satu SOS', '—', 'Alert muncul dengan nama driver dan klip video; notifikasi Telegram/WA diterima.', '', 'must', ''),
      i('acc-4', 'Cabut daya alat', '—', 'Alert offline muncul sesudah ambang, tertutup otomatis saat alat hidup lagi.', '', 'should', ''),
      i('acc-5', 'Satu trip lengkap dari SYOP', '—', 'Trip terhubung ke data alat (id_dsd terisi); skor driver trip terhitung.', '', 'must', ''),
      i('acc-6', 'Kirim ulang paket yang sama', '—', 'Terhitung sebagai duplikat, bukan alert ganda (id unik bekerja).', '', 'should', ''),
    ],
  },
]

export const allItems = () => SECTIONS.flatMap(s => s.items.map(it => ({ ...it, section: s.title })))

export function countByPriority () {
  const out = { must: 0, should: 0, nice: 0 }
  for (const it of allItems()) {
    out[it.priority]++
  }
  return out
}
