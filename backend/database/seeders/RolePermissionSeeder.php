<?php

namespace Database\Seeders;

use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use Illuminate\Database\Seeder;

/**
 * RBAC per-endpoint — Architecture Document Bagian 7.2. Permission bersifat
 * granular per modul, dipetakan ke role sesuai PRD Bagian 4 (Pengguna &
 * Peran) dan akses role pada Wireframe Document Bagian 2. Middleware
 * `permission:<nama>` (lihat App\Http\Middleware\EnsurePermission) membaca
 * daftar ini lewat User::hasPermission().
 */
class RolePermissionSeeder extends Seeder
{
    /**
     * Katalog permission. Kunci = nama permission, nilai = daftar role yang
     * memilikinya. admin_sistem selalu mendapat semua permission (super role
     * konfigurasi sistem — PRD Bagian 10).
     *
     * operational_manager sengaja SELALU disandingkan persis dengan manajemen
     * di setiap baris — fungsinya diminta identik (role terpisah cuma karena
     * kebutuhan penamaan jabatan, bukan cakupan akses yang beda). Kalau nanti
     * permission manajemen berubah, sesuaikan operational_manager juga.
     */
    private const CATALOG = [
        // Master Data (fleets, drivers, mechanics, vendors, warehouses,
        // cost-types, job-types — spareparts dipisah, lihat sparepart.manage
        // di bawah). Admin Logistik SENGAJA cuma dapat .view di sini (lihat
        // sparepart.manage) — dia boleh full CRUD sparepart, tapi cuma boleh
        // lihat data master lain (mirip Fleet Operations dari sisi visibilitas,
        // tapi tanpa wewenang approval/edit pengajuan Fleet Operations).
        'master-data.view' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'admin_it_ga', 'manajemen', 'operational_manager', 'admin_logistik'],
        'master-data.manage' => ['fleet_operations', 'tim_logistik'],

        // Cabang (branches) sengaja DIPISAH dari master-data.manage — ini
        // struktur organisasi (7 cabang PT Pro Energi), bukan data
        // operasional harian seperti driver/vendor/sparepart, jadi hanya
        // Admin Sistem yang boleh CRUD. Role lain (SA, Kepala Pool, Fleet
        // Operations, Tim Logistik, dst) tetap bisa lihat lewat
        // master-data.view yang sudah ada — cuma tidak bisa ubah/hapus.
        'branch.manage' => [],

        // Sparepart DIPISAH dari master-data.manage (beda dari resource
        // master data lain di atas) supaya Admin Logistik bisa full CRUD
        // sparepart TANPA otomatis dapat wewenang CRUD fleet/driver/
        // mechanic/vendor/warehouse/cost-type/job-type juga — kalau
        // sparepart masih nempel di master-data.manage, memisahkan
        // permission Admin Logistik jadi tidak mungkin (satu permission
        // untuk 7 resource sekaligus). fleet_operations & tim_logistik
        // tetap dipertahankan di sini (sebelumnya dapat lewat
        // master-data.manage) supaya kapasitas mereka tidak berubah.
        'sparepart.manage' => ['fleet_operations', 'tim_logistik', 'admin_logistik'],

        // Pengajuan & Work Order — SA membuat pengajuan SEKALIGUS Work Order
        // dalam satu langkah (diagnosis, prioritas, estimasi biaya, pelaksana
        // internal/eksternal, No. TAR langsung terisi di awal untuk
        // perbaikan), DAN setelah disetujui SA sendiri yang menjalankan Work
        // Order (start s/d selesai, termasuk realisasi sparepart — lihat
        // WorkOrderController::realizeItems()) karena mekanik dihapus. Tim
        // Logistik TIDAK terlibat di eksekusi Work Order.
        'request.create' => ['sa'],
        'request.view' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'manajemen', 'operational_manager', 'admin_logistik'],
        'work-order.manage' => ['sa'],
        'work-order.update-status' => ['sa'],

        // Approval — dua tahap SERAGAM per cabang & DINAMIS (data-driven
        // lewat tabel approval_steps, bukan hardcode — lihat
        // ApprovalWorkflowService): Fleet Operations cabang verifikasi dulu
        // (bisa reject; bisa mengedit pengajuan selama gilirannya — lihat
        // request.edit di bawah), baru Kepala Pool cabang approval akhir.
        // Setiap cabang sekarang punya keduanya sendiri (region &
        // leader_operations dihapus total). Tim Logistik TIDAK punya
        // wewenang approval — begitu juga Admin Logistik (dia dapat
        // fleet.view/report.view/request.view seperti Fleet Operations dari
        // sisi VISIBILITAS, tapi sengaja TIDAK dapat approval.view/
        // approval.act/request.edit — perannya cuma lihat + kelola
        // sparepart, bukan approver).
        'approval.view' => ['fleet_operations', 'kepala_pool'],
        'approval.act' => ['fleet_operations', 'kepala_pool'],

        // Fleet Operations mengedit pengajuan SA selama giliran tahap
        // approval-nya — lihat RequestController::update().
        'request.edit' => ['fleet_operations'],

        // Riwayat & Laporan Armada — SA butuh fleet.view supaya bisa membuka
        // Detail Armada (riwayat servis/legalitas) dari armada yang sedang
        // dikerjakannya, meski cuma cabangnya sendiri & read-only (fleet.manage
        // tetap khusus Tim Logistik). Fleet Operations juga melihat seksi
        // dashboard status armada/reliability/profitabilitas yang sama
        // dengan Tim Logistik (fleet.view/report.view menentukan seksi mana
        // yang tampil di Dashboard, lihat src/pages/index.vue), tanpa ikut
        // mengelola data armada.
        // Logistik HO (role global, lihat User::GLOBAL_ROLES) dapat
        // fleet.view/report.view/request.view/master-data.view TANPA
        // pembatasan cabang — bisa melihat proses semua cabang sekaligus,
        // murni pemantauan (tidak ada permission manage/approval sama sekali).
        'fleet.view' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'manajemen', 'operational_manager', 'admin_logistik'],
        'fleet.manage' => ['tim_logistik'],
        'report.view' => ['fleet_operations', 'tim_logistik', 'logistik_ho', 'manajemen', 'operational_manager', 'admin_logistik'],

        // Fleet Monitoring — posisi live driver via integrasi OSPOD (repo
        // terpisah, App\Modules\FleetMonitoring). SAMA role dengan fleet.view
        // karena ini perluasan visibilitas armada yang sudah ada, murni
        // pemantauan (tidak ada aksi manage), jadi tidak perlu role terpisah.
        'fleet-monitoring.view' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'manajemen', 'operational_manager', 'admin_logistik'],

        // Pengiriman — daftar/detail shipment + foto bukti/tanda tangan via
        // integrasi OSPOD (repo terpisah, App\Modules\Shipment). SAMA role
        // dengan fleet-monitoring.view (murni pemantauan, audiens sama)
        // walau permission-nya sengaja dipisah karena data yang ditampilkan
        // beda (riwayat & bukti pengiriman, bukan posisi live).
        'shipment.view' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'manajemen', 'operational_manager', 'admin_logistik'],

        // Penilaian Driver (BRD Penilaian Driver bab 9). view: ranking, profil,
        // event; review: Tim Fleet menandai VALID/FALSE ALARM/EXCLUDED;
        // configure: Logistik Manager (bobot/grade, sinkron, finalisasi skor).
        'driver-score.view' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'manajemen', 'operational_manager', 'admin_logistik'],
        'driver-score.review' => ['sa', 'fleet_operations', 'logistik_ho'],
        'driver-score.configure' => ['sa', 'logistik_ho'],

        // Dashboard Logistik Cabang & Monitoring Center. dashboard.view = lihat 4 dashboard + alert;
        // alert.handle = acknowledge/tangani/tutup alert; monitoring.manage = geofence, shift,
        // target & ambang, profil customer; complaint.manage = catat/tutup komplain customer.
        'dashboard.view' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'manajemen', 'operational_manager', 'admin_logistik'],
        // camera.live = menonton siaran langsung kamera unit/pengemudi (sensitif; akses dicatat di log).
        'camera.live' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'operational_manager', 'admin_logistik'],
        // intercom.talk = bicara/mengirim pesan suara ke speaker kabin unit (dicatat di intercom_logs).
        'intercom.talk' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'operational_manager', 'admin_logistik'],
        'alert.handle' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'operational_manager', 'admin_logistik'],
        'monitoring.manage' => ['sa', 'logistik_ho', 'admin_logistik', 'tim_logistik'],
        'complaint.manage' => ['sa', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'admin_logistik'],

        // Akun login OSPOD (pod_drivers) — TERPISAH dari master-data.view/
        // manage (itu data master Driver TMS sendiri: lisensi/cabang/armada,
        // beda resource). Ini kredensial LOGIN aplikasi driver (No. Telepon +
        // PIN) — sebelumnya SATU-SATUNYA cara reset PIN driver adalah admin
        // menjalankan `php artisan pod:provision-driver` manual di server
        // OSPOD (lihat catatan di OSPOD mobile/login_screen.dart).
        // pod-account.view dibagi luas (dispatcher/manajemen perlu tahu
        // siapa yang punya akun & status terkuncinya), pod-account.manage
        // lebih sempit — admin_it_ga (pemilik akses infrastruktur/akun) &
        // tim_logistik (paling sering menerima laporan "lupa PIN" dari
        // driver di lapangan, lihat tombol "Lupa PIN?" di app driver).
        'pod-account.view' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'admin_it_ga', 'manajemen', 'operational_manager'],
        'pod-account.manage' => ['admin_it_ga', 'tim_logistik'],

        // Modul baru: dipisah dari permission lama supaya bisa dibatasi ke IT
        // sementara waktu (lihat App\Support\NewModuleAccess).
        'logistics-report.view' => ['fleet_operations', 'tim_logistik', 'logistik_ho', 'manajemen', 'operational_manager', 'admin_logistik'],
        'stock-history.view' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'admin_it_ga', 'manajemen', 'operational_manager', 'admin_logistik'],
        'notification.resolve' => ['sa', 'fleet_operations', 'kepala_pool', 'tim_logistik', 'logistik_ho', 'admin_it_ga', 'manajemen', 'operational_manager', 'admin_logistik'],

        // Asset Registry
        'asset.view' => ['admin_it_ga', 'manajemen', 'operational_manager'],
        'asset.manage' => ['admin_it_ga'],

        // Manajemen tahap approval (Approval Workflow Engine dinamis) —
        // dibatasi ke Admin Sistem saja, sama seperti rbac.manage/
        // user.manage/audit-log.view/system-log.view di bawah.
        'approval-step.manage' => [],

        // Audit Trail (NFR-05 Auditability) — bersifat sensitif, dibatasi
        // ke Admin Sistem saja (sama seperti rbac.manage/user.manage/
        // system-log.view di bawah).
        'audit-log.view' => [],

        // Manajemen Role & Permission (RBAC) — PRD Bagian 4: Admin Sistem
        // "Mengatur ... RBAC (role/permission)". Dibatasi ke Admin Sistem
        // saja, sama seperti audit-log.view.
        'rbac.manage' => [],

        // Manajemen Pengguna (buat akun, tetapkan role/cabang) — PRD
        // Bagian 4: Admin Sistem. Dipisah dari rbac.manage karena secara
        // konsep beda (akun vs. definisi role/permission), meski sama-sama
        // hanya untuk Admin Sistem.
        'user.manage' => [],

        // Log aplikasi (Laravel log) — supaya Admin Sistem tahu kalau ada
        // error di server tanpa akses SSH. Dibatasi ke Admin Sistem saja,
        // sama seperti audit-log.view/rbac.manage/user.manage.
        'system-log.view' => [],
    ];

    public function run(): void
    {
        // Role::all()->keyBy('name') TIDAK bisa dipakai dengan ->only() di sini:
        // Illuminate\Database\Eloquent\Collection meng-override only() untuk
        // memfilter berdasarkan primary key model (id), bukan key array hasil
        // keyBy(). pluck('id', 'name') menghasilkan base Support\Collection
        // biasa sehingga ->only($roleNames) bekerja sesuai key nama role.
        $roleIdsByName = Role::pluck('id', 'name');
        $adminSistemId = $roleIdsByName->get('admin_sistem');

        foreach (self::CATALOG as $permissionName => $roleNames) {
            $permission = Permission::firstOrCreate(['name' => $permissionName]);

            $roleIds = $roleIdsByName->only($roleNames)->values();
            if ($adminSistemId) {
                $roleIds->push($adminSistemId);
            }

            $permission->roles()->syncWithoutDetaching($roleIds->unique());
        }
    }
}
