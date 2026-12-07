<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Tambah 'IZIN' (izin trayek/operasional) ke enum doc_type — permintaan
     * fitur eksplisit (reminder dokumen legalitas: STNK, KIR, asuransi,
     * izin). Enum MySQL diubah via raw SQL karena Schema::table() tidak
     * punya API bawaan untuk mengubah daftar nilai enum.
     *
     * Guard driver mysql: `MODIFY` adalah sintaks MySQL, tidak dikenal
     * SQLite (dipakai phpunit.xml untuk testing, lihat DB_CONNECTION di
     * situ) — sebelumnya bikin SEMUA Feature test yang pakai
     * RefreshDatabase gagal total sejak migrasi ini ditambahkan (baru
     * ketahuan sekarang karena repo ini belum punya Feature test sama
     * sekali sebelumnya, lihat FleetMonitoringControllerTest). Konsekuensi:
     * di SQLite/testing, doc_type 'IZIN' tidak akan lolos CHECK constraint
     * (kolom tetap terbentuk dengan daftar nilai awal dari
     * create_fleet_legal_docs_table) — cukup untuk test yang tidak
     * menyentuh nilai 'IZIN' secara spesifik; produksi (selalu MySQL)
     * tidak terpengaruh sama sekali.
     */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE fleet_legal_docs MODIFY doc_type ENUM('STNK', 'KIR', 'PAJAK', 'ASURANSI', 'IZIN') NOT NULL");
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE fleet_legal_docs MODIFY doc_type ENUM('STNK', 'KIR', 'PAJAK', 'ASURANSI') NOT NULL");
    }
};
