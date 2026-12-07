# Integrasi n8n — Ekspor Otomatis Laporan Pengiriman ke Excel

> Status: **Rencana/Dokumentasi persiapan**, belum diimplementasikan di production. Dibuat atas permintaan user untuk menarik data Pengiriman (Shipment) dari TMS ke file Excel secara otomatis pada jadwal tertentu memakai n8n, dengan hasil awal mendarat di PC lokal user. Dokumen ini murni referensi teknis — **tidak ada kode yang diubah, di-commit, atau di-push** untuk membuat/memvalidasi dokumen ini.
>
> **Sudah diverifikasi end-to-end di lingkungan lokal** (backend lokal, database lokal, OSPOD lokal yang kebetulan sedang menyala di `127.0.0.1:8001`): dibuat role `automation_n8n` (permission `shipment.view` saja) + user `automation.n8n` (cabang dikosongkan) langsung di database lokal lewat `php artisan tinker` — bukan lewat commit kode. Hasil tes lewat curl: login sukses dapat token, akses ke endpoint di luar scope (`/fleets`) benar-benar ditolak 403, dan `GET /shipments/export?format=xlsx` mengembalikan file Excel asli berisi 438 baris data pengiriman nyata. Mekanismenya terbukti benar — yang masih menunggu cuma Prasyarat #0 di bawah (deploy ke production), bukan lagi soal apakah alurnya jalan atau tidak.

Ada satu **koreksi dari draf pertama dokumen ini**: endpoint login yang benar adalah `POST /api/v1/auth/login`, bukan `/api/v1/login` — sudah diperbaiki di seluruh dokumen ini setelah ketahuan lewat pengujian curl langsung.

## 0. Prasyarat yang WAJIB dibereskan dulu (blocker)

Modul **Pengiriman/Shipment** (`App\Modules\Shipment`, endpoint `GET /api/v1/shipments/export`) yang akan dipakai integrasi ini **belum ada di production** — statusnya masih `untracked` di working directory lokal (belum pernah `git commit`), bagian dari pekerjaan integrasi OSPOD (POD Driver) yang lebih besar dan sengaja ditunda dulu (lihat pembahasan sebelumnya di sesi ini). Sebelum n8n bisa memanggil endpoint ini sama sekali, harus selesai dulu secara berurutan:

1. **Review & commit** modul `App\Modules\Shipment` (+ `App\Modules\FleetMonitoring`, `App\Modules\PodAccount` yang jadi satu paket — semuanya saling terkait lewat integrasi OSPOD) ke git.
2. **Deploy ke production** — `git pull` di server + rebuild `tms-frontend` + restart `tms-backend`/`tms-scheduler`, sama seperti langkah deploy sebelumnya.
3. **Isi environment variable OSPOD di `.env` production** (backend `App\Modules\Shipment\Services\ShipmentService` akan diam-diam mengembalikan "tidak bisa memuat data" kalau ini kosong — lihat `ShipmentService::request()`):
   ```env
   OSPOD_API_BASE_URL=<url API OSPOD, didapat dari tim OSPOD>
   OSPOD_TMS_API_KEY=<API key yang DIBERIKAN OLEH tim OSPOD ke TMS>
   ```
   Catatan: ini **beda** dari `OSPOD_CONSUMER_API_KEY` (itu untuk arah sebaliknya — OSPOD memanggil masuk ke TMS, dipakai fitur lain). Jangan tertukar.
4. **Pastikan OSPOD sendiri reachable & mengembalikan data nyata** dari `OSPOD_API_BASE_URL` — tanpa ini endpoint akan konsisten mengembalikan HTTP 502.

Sisa dokumen ini mengasumsikan keempat langkah di atas sudah selesai.

## 1. Gambaran alur

```mermaid
sequenceDiagram
    participant N as n8n (Schedule Trigger)
    participant T as TMS API (tms.proenergi.com)
    participant O as OSPOD (backend terpisah)
    participant PC as PC Lokal User

    N->>T: POST /api/v1/auth/login (username+password akun khusus n8n)
    T-->>N: token Sanctum (Bearer)
    N->>T: GET /api/v1/shipments/export?format=xlsx&date_from=...&date_to=...<br/>Header: Authorization Bearer token
    T->>O: GET {OSPOD_API_BASE_URL}/tms/shipments (berkali-kali, per halaman)
    O-->>T: data shipment mentah
    T-->>N: file .xlsx (binary response)
    N->>PC: tulis file ke folder lokal
```

Poin penting dari kode yang sudah diverifikasi:
- Endpoint `GET /shipments/export` mengumpulkan **SELURUH** halaman yang cocok dari OSPOD (bukan cuma satu halaman layar), dibatasi maksimum 200 halaman × 100 baris = 20.000 baris per panggilan (`ShipmentService::listAll()`) — cukup aman dari request storm kalau rentang tanggal kelupaan diisi.
- Filter `date_from`/`date_to` (dan `status`, `search`) diteruskan mentah-mentah ke OSPOD — semantik pastinya (apakah berdasar tanggal muat, tanggal dibuat, dll.) ditentukan di sisi OSPOD, bukan TMS. Perlu dikonfirmasi ke tim OSPOD kalau butuh presisi.
- Hasil export **otomatis ter-scope per cabang** kalau akun yang dipakai adalah role bercabang (`isBranchScoped()` bernilai true) — untuk laporan LINTAS SEMUA CABANG, akun yang dipakai n8n harus **tidak** branch-scoped (lihat Bagian 2).

## 2. Persiapan di sisi TMS: akun khusus untuk n8n

**Jangan** pakai akun pribadi siapa pun untuk automation ini. Buat akun service khusus dengan hak akses seminimal mungkin (prinsip least-privilege) — hanya bisa memanggil endpoint export Pengiriman, tidak lebih.

### 2.1. Buat role custom baru (bukan pakai role bawaan)

Role bawaan yang punya permission `shipment.view` (`sa`, `fleet_operations`, `kepala_pool`, `tim_logistik`, `logistik_ho`, `manajemen`, `admin_logistik`) semuanya membawa banyak permission lain sekaligus (`master-data.view`, `request.view`, `fleet.view`, dll. — lihat `RolePermissionSeeder`). Untuk akun bot, itu privilege berlebih. Buat role baru khusus:

1. Login sebagai Admin Sistem → menu **Role & Permission** (`/rbac`, permission `rbac.manage`).
2. Tambah Role baru, nama misalnya `automation_n8n` (huruf kecil, underscore, tanpa spasi).
3. Di pengaturan permission role ini, centang **hanya** `shipment.view`. Jangan centang yang lain.

### 2.2. Buat user untuk role ini, TANPA cabang (branch = kosong)

Ini kuncinya: `User::isBranchScoped()` mengembalikan `false` (artinya lintas-cabang / tidak dibatasi) kalau `branch_id` user tersebut `NULL` — **terlepas dari nama role-nya**. Jadi:

1. Menu **Manajemen User** (`/users`, permission `user.manage`) → Tambah User.
2. Isi Nama (mis. "Automation n8n"), Username (mis. `automation.n8n`), Email (boleh alamat internal, mis. `automation-n8n@proenergi.co.id`), Password (buat yang kuat & acak, simpan di password manager).
3. Role: pilih `automation_n8n` (dari langkah 2.1).
4. **Cabang: biarkan kosong/tidak dipilih.** Ini membuat akun ini melihat data SEMUA cabang saat memanggil export.
5. Status: Aktif.

Hasil akhir: akun ini HANYA bisa memanggil `GET /shipments/export` (dan endpoint lain yang butuh `shipment.view` saja), melihat semua cabang, dan tidak bisa apa-apa lagi di TMS (tidak bisa approve, tidak bisa ubah master data, dll.).

## 3. Kontrak API yang dipakai n8n

### 3.1. Login — dapatkan token

```
POST https://tms.proenergi.com/api/v1/auth/login
Content-Type: application/json

{
  "username": "automation.n8n",
  "password": "<password akun ini>"
}
```

Respons sukses (200):
```json
{
  "data": {
    "token": "1|abcdef123456...",
    "user": { "...": "..." }
  }
}
```

Catatan penting: token Sanctum di TMS **tidak pernah kedaluwarsa** (`config/sanctum.php` → `expiration => null`). Artinya n8n **boleh** login sekali lalu simpan token itu selamanya (Opsi B di bawah), **atau** login ulang tiap kali workflow jalan (Opsi A) — keduanya valid, tidak ada masalah token expired mendadak. Tapi setiap panggilan `/login` membuat token BARU (tidak menghapus token lama), jadi kalau pilih login-ulang-tiap-run, tabel `personal_access_tokens` akan terus bertambah baris untuk akun ini seiring waktu (bukan bug yang berbahaya, cuma housekeeping — bisa dibersihkan berkala lewat `php artisan tinker` kalau dirasa perlu).

### 3.2. Ekspor Pengiriman

```
GET https://tms.proenergi.com/api/v1/shipments/export?format=xlsx&date_from=2026-09-01&date_to=2026-09-30
Authorization: Bearer <token>
```

Parameter query (semua opsional):
| Param | Nilai | Keterangan |
|---|---|---|
| `format` | `xlsx` (default) atau `csv` | |
| `date_from` | `YYYY-MM-DD` | diteruskan ke OSPOD |
| `date_to` | `YYYY-MM-DD` | diteruskan ke OSPOD |
| `status` | sesuai status shipment di OSPOD | opsional |
| `search` | teks bebas | opsional |

Respons sukses: **binary file** (`Content-Type: application/vnd.openxmlformats...` untuk xlsx), bukan JSON — di n8n, response format HTTP Request node harus di-set ke **"File"**, bukan "JSON".

Respons gagal (502): `{"message": "Tidak bisa memuat data pengiriman dari OSPOD."}` — berarti OSPOD tidak bisa dihubungi atau env var OSPOD belum diisi (lihat Bagian 0).

Kolom yang ada di file Excel hasil export (urutan sesuai `ShipmentReportExport::headings()`):
No. DO, No. SPJ, Status, Tanggal Muat, Customer, Driver, Kendaraan, Cabang, Lokasi Muat, Lokasi Bongkar, Produk, Volume Muatan (L), Realisasi Volume (L), Selisih (L), Durasi Muat (menit), Durasi Bongkar (menit), Durasi Total (menit).

## 4. Setup Workflow n8n (Fase 1 — hasil ke PC lokal)

Asumsi: n8n dijalankan **di PC lokal user sendiri** (bukan di server), supaya node "tulis file" bisa langsung menyentuh filesystem PC tersebut. Dua cara paling praktis menjalankan n8n secara lokal:

- **n8n Desktop** (aplikasi resmi n8n untuk Windows/Mac) — paling sederhana, tidak perlu Docker.
- **Docker** (`docker run -it --rm -p 5678:5678 -v ~/n8n-data:/home/node/.n8n n8nio/n8n`) — kalau sudah familiar Docker. **Penting**: kalau pakai Docker, node "tulis file" di n8n akan menulis ke *dalam container*, bukan langsung ke PC — harus tambah **volume mount** lagi khusus untuk folder output (mis. `-v ~/Documents/Laporan-TMS:/output`), lalu di workflow tulis ke path `/output/...` supaya benar-benar muncul di folder `~/Documents/Laporan-TMS` pada PC.

### 4.1. Node 1 — Schedule Trigger

Jenis: **Schedule Trigger**. Atur jadwal sesuai kebutuhan, misalnya "Every day at 07:00" (cron: `0 7 * * *`).

### 4.2. Node 2 — HTTP Request (Login)

- Method: `POST`
- URL: `https://tms.proenergi.com/api/v1/auth/login`
- Body (JSON): `{"username": "automation.n8n", "password": "..."}`
- **Simpan username/password lewat n8n Credential** (tipe "Header Auth" tidak cocok di sini karena body-nya JSON biasa — cukup pakai n8n **Credential type "Generic - HTTP Basic/Custom"** atau paling sederhana simpan sebagai n8n **environment variable**/**Credential "HTTP Request" → JSON body dengan expression merujuk credential**, JANGAN ditulis polos di dalam node). Detail konkretnya tergantung versi n8n yang dipakai — intinya: kredensial tidak boleh terlihat mentah kalau workflow di-export/dibagikan.

### 4.3. Node 3 — HTTP Request (Export)

- Method: `GET`
- URL (expression, tanggal dihitung dinamis oleh n8n, contoh untuk "kemarin"):
  ```
  https://tms.proenergi.com/api/v1/shipments/export?format=xlsx&date_from={{ $now.minus(1, 'day').toFormat('yyyy-MM-dd') }}&date_to={{ $now.minus(1, 'day').toFormat('yyyy-MM-dd') }}
  ```
- Header: `Authorization: Bearer {{ $node["HTTP Request - Login"].json.data.token }}` (sesuaikan nama node referensinya)
- **Response Format: `File`** (bukan JSON) — ini yang paling sering kelewat, kalau salah maka isi file akan rusak/ter-parse sebagai teks.

### 4.4. Node 4 — Write Binary File (atau "Read/Write Files from Disk" di versi n8n terbaru)

- Path tujuan: folder lokal PC, contoh:
  - Windows: `C:\Users\<nama>\Documents\Laporan-Pengiriman-TMS\laporan-pengiriman-{{ $now.toFormat('yyyy-MM-dd') }}.xlsx`
  - Mac/Linux: `/Users/<nama>/Documents/Laporan-Pengiriman-TMS/laporan-pengiriman-{{ $now.toFormat('yyyy-MM-dd') }}.xlsx`
  - Kalau n8n jalan di Docker: `/output/laporan-pengiriman-{{ $now.toFormat('yyyy-MM-dd') }}.xlsx` (lihat catatan volume mount di atas).

Hasil akhir: setiap hari jam 07:00, file Excel baru otomatis muncul di folder tersebut, berisi data pengiriman hari sebelumnya.

## 5. Keamanan

- Kredensial akun `automation.n8n` **hanya** disimpan di n8n Credential vault (terenkripsi oleh n8n), tidak pernah ditulis polos di node/expression.
- Kalau token/password ini bocor, dampaknya terbatas HANYA ke data Pengiriman lintas-cabang (baca-saja) — bukan akses penuh TMS — karena role `automation_n8n` cuma punya `shipment.view`. Ini alasan utama kenapa Bagian 2 (role+user khusus) tidak boleh dilewati/diganti pakai akun pribadi.
- Karena token Sanctum tidak pernah kedaluwarsa, **rotasi manual berkala** (mis. tiap 6 bulan: ganti password akun ini di `/users`, lalu update credential di n8n) adalah praktik baik meski tidak wajib secara teknis.
- Saat ini **belum ada UI untuk mencabut/melihat daftar token aktif** suatu akun — kalau perlu mencabut token yang bocor, satu-satunya cara saat ini adalah lewat `php artisan tinker` di server (`$user->tokens()->delete()`), bukan lewat halaman admin. Dicatat sebagai keterbatasan, bukan sesuatu yang perlu dibangun sekarang kecuali dibutuhkan.

## 6. Uji coba & troubleshooting

- Test manual dulu pakai `curl` sebelum menyusun workflow n8n, supaya kalau ada error jelas itu masalah API/config, bukan salah setting node n8n:
  ```bash
  curl -s -X POST https://tms.proenergi.com/api/v1/auth/login \
    -H "Content-Type: application/json" \
    -d '{"username":"automation.n8n","password":"..."}'

  curl -s "https://tms.proenergi.com/api/v1/shipments/export?format=xlsx" \
    -H "Authorization: Bearer <token dari respons di atas>" \
    -o test-export.xlsx
  ```
- Kalau dapat `502` → cek Bagian 0 (env OSPOD belum diisi / OSPOD down).
- Kalau dapat `403` → akun n8n belum benar-benar dapat permission `shipment.view` (cek role-nya di `/rbac`).
- Kalau file `.xlsx` hasil unduh corrupt/tidak bisa dibuka → di n8n, pastikan Response Format node HTTP Request di-set `File`, bukan `JSON`/`Text`.

## 7. Roadmap lanjutan (opsional, di luar cakupan Fase 1 ini)

Kalau nanti n8n dipindah ke server (bukan lagi PC lokal), "tulis file lokal" tidak lagi masuk akal karena filenya akan mendarat di disk server, bukan di PC user. Opsi lanjutan yang bisa dieksplorasi saat itu (belum perlu diputuskan sekarang):
- Node **Email** — kirim file sebagai lampiran ke alamat email user.
- Node **Google Drive**/**OneDrive** — upload ke folder yang sudah di-sync ke PC user lewat aplikasi desktop Drive/OneDrive masing-masing.
- SFTP/SMB ke PC user (kalau PC selalu menyala & reachable dari server — biasanya kurang praktis untuk PC kantor biasa).

Tidak ada keputusan yang perlu diambil untuk opsi-opsi ini sekarang — dicatat sebagai referensi kalau kebutuhannya berkembang.
