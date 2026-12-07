<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kategori kerusakan TERSTRUKTUR (dipilih saat pengajuan perbaikan) — menggantikan tebakan dari kata kunci diagnosis di dashboard Fleet.
        Schema::table('requests', function (Blueprint $table) {
            $table->string('failure_category', 30)->nullable()->after('diagnosis')->index();
        });
    }

    public function down(): void
    {
        Schema::table('requests', function (Blueprint $table) {
            $table->dropColumn('failure_category');
        });
    }
};
