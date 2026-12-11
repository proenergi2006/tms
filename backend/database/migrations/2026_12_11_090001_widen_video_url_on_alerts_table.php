<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Link video McEasy (signed URL) bisa lebih dari 500 karakter.
    public function up(): void
    {
        Schema::table('alerts', function (Blueprint $table) {
            $table->text('video_url')->nullable()->change();
        });
    }

    // Sengaja kosong: mengecilkan kembali akan memotong link yang sudah tersimpan.
    public function down(): void {}
};
