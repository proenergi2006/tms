# Integrasi Perangkat Telematika (MDVR / GPS / ADAS / DMS / CANbus)

Panduan menyambungkan platform cloud vendor ke TMS. Seluruh sisi TMS (alert, penilaian driver, dashboard,
peta) sudah siap dan diuji dengan simulator — **menyambungkan vendor hanya berarti mengirim data dalam
format kanonik di bawah ini**, atau menulis satu adapter bila format vendor berbeda.

```
Alat di unit → platform vendor ─┬─ webhook ──► POST /api/v1/telematics/webhook/{vendor}
                                └─ REST   ◄── php artisan telematics:pull  (tiap 5 menit + rekonsiliasi 02:00)
                                              │
                          item kanonik ──► TelematicsIngestService
                                              ├─ position → vehicle_states / Monitoring Center / alert stop, idle, jam kerja, tanpa login
                                              ├─ fuel     → penurunan BBM mencurigakan (alert kritis)
                                              ├─ event    → alert + Penilaian Driver (DriverScoringService::ingestEvent)
                                              ├─ trip     → konsumsi km/L, idle per hari (dashboard Fleet)
                                              ├─ session  → login RFID/face driver di unit (atribusi driver)
                                              └─ health   → status perangkat online/offline, kamera ditutup
```

## 1. Konfigurasi vendor
`config/telematics.php` + `.env` (rahasia **hanya** di env, tidak di database):

```
TELEMATICS_GENERIC_SECRET=...        # kunci HMAC webhook
TELEMATICS_GENERIC_BASE_URL=...      # (opsional) base URL REST vendor untuk telematics:pull
TELEMATICS_GENERIC_TOKEN=...         # (opsional) bearer token REST vendor
```
Vendor baru = tambah satu entri di `config/telematics.php`. Tanpa secret, webhook ditolak (fail-closed).

## 2. Webhook
```
POST /api/v1/telematics/webhook/{vendor}
X-Timestamp: <unix detik>
X-Signature: sha256=HMAC_SHA256(secret, X-Timestamp + "." + rawBody)
```
- Selisih jam > 300 dtk ditolak (cegah replay). Balasan `202 {received, duplicates, failed}`.
- Idempoten: pasangan `kind:id` yang sama tidak diproses dua kali — aman dikirim ulang oleh vendor.
- Satu item rusak tidak menggagalkan item lain; item gagal tercatat di `telematics_raw_events.error`.

## 3. Payload kanonik
```json
{ "items": [
  { "kind": "event",    "id": "evt-1", "device_id": "D-1", "plate": "KT 1234 AB", "driver_id": 691,
    "code": "DMS_FATIGUE_L2", "time": "2026-11-04T03:10:00Z", "lat": -0.502, "lng": 117.153,
    "speed": 64, "video_url": "https://...", "detail": {} },
  { "kind": "position", "id": "pos-1", "plate": "KT 1234 AB", "time": "...", "lat": -0.5, "lng": 117.1,
    "speed": 63, "heading": 90, "ignition": true, "driver_id": 691 },
  { "kind": "fuel",     "id": "f-1", "plate": "KT 1234 AB", "time": "...", "level_liters": 182.5,
    "rpm": 1450, "odometer_km": 123456.7, "engine_hours": 4321.5 },
  { "kind": "trip",     "id": "t-1", "plate": "KT 1234 AB", "start": "...", "end": "...",
    "distance_km": 214.3, "fuel_liters": 88.1, "idle_minutes": 42, "max_speed": 78 },
  { "kind": "session",  "id": "s-1", "plate": "KT 1234 AB", "driver_id": 691, "action": "login|logout",
    "time": "...", "source": "rfid|face" },
  { "kind": "health",   "id": "h-1", "device_id": "D-1", "plate": "KT 1234 AB", "time": "...", "camera_status": "ok|blocked|fault" }
] }
```
- `plate` = kunci utama pengait. `driver_id` = `syop_driver_id` (opsional; bila kosong dipakai sesi login lalu SPJ aktif).
- Waktu dalam ISO 8601 (zona waktu tertulis jelas; TMS menyimpan apa adanya).

### Kode event yang dikenali (`code`, tak peka huruf besar-kecil)
`DMS_FATIGUE_L1`, `DMS_FATIGUE_L2`, `DMS_YAWN`, `DMS_PHONE`, `DMS_SMOKING`, `DMS_SEATBELT`, `DMS_DISTRACTION`,
`CAMERA_BLOCKED`, `ADAS_FORWARD_COLLISION`, `ADAS_LANE_DEPARTURE`, `ADAS_HEADWAY`, `HARSH_BRAKING`,
`HARSH_ACCELERATION`, `HARSH_CORNERING`, `OVERSPEED`, `IDLE_LONG`, `FUEL_OVER_STANDARD`, `MANHOLE_OPEN`,
`BOTTOM_LOADING`, `SOS`.
Kode vendor yang berbeda dipetakan di tabel `telematics_event_maps` (`vendor`, `vendor_code` → `event_type`, `level`,
`alert_severity`) tanpa ubah kode. Katalog bawaan: `app/Modules/Monitoring/Telematics/EventCatalog.php`.

Aturan khusus: `MANHOLE_OPEN` dan `BOTTOM_LOADING` hanya dianggap pelanggaran (zero tolerance, alert kritis)
bila titiknya **di luar geofence resmi** (terminal/depot/customer/site — dikelola di Pengaturan → Geofence).

## 4. Atribusi driver (BR-05)
1. `driver_id` dari perangkat → 2. sesi login RFID/face di unit (`kind: session`) → 3. driver pada SPJ aktif
(ditandai **perlu konfirmasi**). Unit berjalan tanpa login memicu alert (BR-06).

## 5. Bila format vendor berbeda
Salin `app/Modules/Monitoring/Telematics/ExampleVendorProvider.php`, ubah `parseWebhook()` (dan `pull()` bila perlu)
agar menghasilkan item kanonik di atas, lalu daftarkan di `config/telematics.php`. Tidak ada kode lain yang berubah.
Alternatif: terjemahkan di n8n/middleware dan kirim payload kanonik ke webhook `generic`.

## 6. Yang dibangkitkan otomatis
| Kondisi | Alert | Catatan |
|---|---|---|
| Event DMS/ADAS kritis | kritis/tinggi, dengan klip video | masuk Penilaian Driver (perlu review Tim Fleet) |
| Man hole/bottom loading di luar geofence | kritis | zero tolerance |
| Penurunan BBM > 30 L / 10 mnt di luar lokasi resmi | kritis | ambang di Pengaturan |
| Stop > 20 mnt di luar geofence (sedang bawa SPJ) | tinggi | |
| Idle mesin hidup > 15 mnt | sedang | event efisiensi |
| Mengemudi > 4 jam tanpa istirahat 15 mnt | tinggi | event perilaku |
| Unit jalan tanpa login | sedang | |
| Perangkat tak mengirim data > 30 mnt | tinggi (eskalasi kritis) | tertutup otomatis saat online lagi |
| ETA terlambat, servis terlewat, SOS app driver | tinggi / sedang / kritis | dari OSPOD & master armada |

## 7. Checklist syarat teknis untuk RFQ vendor
Webhook + REST API terdokumentasi dan akun sandbox; katalog kode event & level; zona waktu data; payload event memuat
device, plat, ID driver, waktu, koordinat, kecepatan, URL klip (retensi ≥ 30 hari); API daftar RFID/face driver dan
push geofence; data CANbus (BBM + satuan, odometer, engine hours, idle); endpoint status perangkat (online, kamera
ditutup); buffer & kirim ulang saat sinyal hilang; ekspor riwayat dan batas rate API; HMAC/token + HTTPS.

## 8. Menguji tanpa hardware
```
php artisan monitoring:simulate --confirm --branches=SMD,JKT   # isi data contoh (ditolak di produksi), badge SIMULASI tampil
php artisan monitoring:simulate --confirm --purge              # bersihkan
php artisan monitoring:evaluate                                # bangkitkan alert berkala secara manual
```
Simulator mengisi data **lewat jalur ingest yang sama** dengan perangkat asli.

## 9. Belum tercakup
Deviasi rute baku (butuh master rute & pemetaan trip→rute), integrasi invoice (POD → invoice, menunggu pemetaan
`pro_invoice_admin` ke DO/POD), baseline konsumsi per rute (saat ini per kapasitas tangki), pemutar video di dalam
TMS (saat ini membuka URL klip vendor), dan notifikasi WhatsApp/Telegram.

## Kamera live (MDVR/DMS)

TMS tidak menyimpan atau meneruskan video. Browser memutar stream langsung dari alamat yang diberikan adapter vendor.

- Endpoint: `GET /api/v1/monitoring/live-stream?plate=B 1234 XX` (izin `camera.live`, dibatasi cabang unit). Setiap akses dicatat di log (`camera.live`: user, plat, waktu).
- Cara mengaktifkan: isi `TELEMATICS_<NAMAVENDOR>_LIVE_URL` di `.env`, mis. `https://host/live/{device_id}/{channel}.m3u8` (`{device_id}`, `{channel}`, `{plate}` diganti otomatis) dan `TELEMATICS_<NAMAVENDOR>_LIVE_TYPE` (`hls` | `mp4` | `iframe`). Default dua kanal: 1 = kamera jalan, 2 = kamera pengemudi (DMS).
- Vendor yang butuh token sesaat/signed URL: override `liveStreams()` di adapternya (lihat `TelematicsProvider`).
- Format yang didukung browser: HLS (.m3u8, lewat hls.js), MP4, atau iframe halaman player vendor. RTSP/RTMP murni **tidak** bisa diputar browser — minta vendor menyediakan HLS/WebRTC atau jalankan gateway (mis. MediaMTX) yang mengubahnya ke HLS.
- Tombol "Kamera Live" ada di Detail Pengiriman, tabel Pengiriman Aktif (Monitoring Center), dan dialog alert. Di mode simulasi hanya stream contoh (DEMO).
- Hubungi driver: tombol Telepon (`tel:`) dan WhatsApp memakai nomor driver; belum ada panggilan suara/video di dalam aplikasi.

## Fitur pendukung dashboard (rute, notifikasi, banding)

- **Rute baku & deviasi:** master di Pengaturan → Rute baku (titik muat → tujuan, jarak baku, toleransi %, baseline km/L). Saran rute otomatis dari riwayat trip (min. 3 trip, median jarak). Trip final yang jaraknya melebihi baku + toleransi memunculkan alert `route_deviation` dan event skor SOP. Baseline BBM unit memakai rata-rata tertimbang baseline rute dari trip-nya; tanpa rute, tetap baseline per kapasitas. Titik muat/tujuan berasal dari `terminal` dan `tujuan` di `/api/tms/trip-metrics` OSPOD.
- **POD → invoice:** hari dari POD terkirim sampai invoice terbit, dibaca read-only dari SYOP (`pro_invoice_admin_detail.id_dsd` ⨝ `pro_invoice_admin`) lewat `SyopDataProviderInterface::getInvoiceByDsd`. Trip yang belum ditagih tidak dihitung; SYOP tak terjangkau → tampil "—".
- **Penyebab WO:** kolom `requests.failure_category` dipilih saat pengajuan perbaikan; pengajuan lama tanpa kategori masih ditebak dari kata kunci diagnosis.
- **Notifikasi alert:** Telegram (`TELEGRAM_BOT_TOKEN`) dan WhatsApp lewat gateway generik (`WHATSAPP_GATEWAY_URL`, `WHATSAPP_GATEWAY_TOKEN`, form `target`+`message`, header `Authorization`). Diatur di Pengaturan → Notifikasi (aktif, severity minimum, penerima umum/per cabang, eskalasi SLA terlewat, tombol tes). Data simulasi tidak pernah dikirim. Eskalasi berjalan di `monitoring:evaluate` (tiap 5 menit).
- **Klip video alert:** diputar langsung di TMS (MP4 atau HLS).
- **Skor & banding driver:** PWA → `GET /api/drivers/me/score` dan `POST /api/drivers/me/score/events/{id}/appeal` (OSPOD meneruskan ke TMS `/api/v1/ospod/driver-score[...]` dengan `X-OSPOD-Api-Key`; id driver selalu dari token). Banding maksimal 14 hari setelah kejadian, satu per event; tim logistik memutuskan di Penilaian Driver → Banding (diterima = event jadi FALSE_ALARM, skor dihitung ulang).

## Intercom control tower → speaker kabin

Dari jendela Kamera Live (izin `intercom.talk`), operator bisa bicara ke unit dengan dua cara. Setiap pemakaian tercatat di `intercom_logs`.

- **Pesan suara (TTS):** teks (pesan cepat di Pengaturan → `voice_presets`, atau ketik bebas ≤120 karakter) dibacakan di speaker unit. Aktifkan dengan `TELEMATICS_<NAMAVENDOR>_VOICE=true`; adapter generik memanggil `POST {base_url}/devices/{device_id}/voice {text}` (Bearer token). Vendor lain: override `sendVoice()`.
- **Bicara langsung (tahan untuk bicara):** browser mengirim audio mikrofon (`audio/webm;codecs=opus`, potongan 250 ms, WebSocket biner) ke gateway audio vendor di `TELEMATICS_<NAMAVENDOR>_INTERCOM_URL` (`{device_id}`/`{plate}` diganti otomatis). Vendor yang butuh format lain (mis. PCM 8 kHz / JT1078) cukup dibuatkan gateway/adaptor konversi; atur `..._INTERCOM_FORMAT`.
- Endpoint: `GET /monitoring/intercom?plate=`, `POST /monitoring/intercom/voice`, `POST /monitoring/intercom/talk-log`. Dibatasi cabang unit. Mode simulasi tidak menyentuh vendor: pesan hanya dicatat sebagai demo dan suara Anda diputar balik di browser.
- Checklist RFQ vendor: dukungan audio dua arah (talkback) ke speaker kabin, API/gateway untuk TTS atau audio, format audio yang diterima, dan latensi.
