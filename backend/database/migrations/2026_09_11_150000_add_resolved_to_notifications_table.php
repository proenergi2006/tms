<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sebelumnya notifikasi cuma punya status is_read — begitu dibaca, alert-nya
 * "hilang" dari perhatian tanpa ada jejak apakah masalahnya SUNGGUH
 * ditindaklanjuti atau cuma di-dismiss. resolved_at/resolved_by/note
 * mencatat tindak lanjut secara eksplisit, TERPISAH dari is_read (baca ≠
 * selesai ditangani).
 *
 * KEPUTUSAN CAKUPAN: resolve per-BARIS notifikasi (bukan per-"insiden"
 * bersama lintas semua penerima) — sama dengan is_read yang sudah ada,
 * setiap penerima menandai sendiri. Konsekuensinya: kalau satu insiden
 * mengirim ke beberapa tim_logistik/admin_sistem sekaligus, masing-masing
 * tetap perlu menandai sendiri (redundan tapi lebih akuntabel — jelas SIAPA
 * yang sudah menindaklanjuti, bukan cuma "sudah ada yang menindaklanjuti").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->timestamp('resolved_at')->nullable()->after('is_read');
            $table->foreignId('resolved_by_user_id')->nullable()->after('resolved_at')->constrained('users')->nullOnDelete();
            $table->text('resolution_note')->nullable()->after('resolved_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('resolved_by_user_id');
            $table->dropColumn(['resolved_at', 'resolution_note']);
        });
    }
};
