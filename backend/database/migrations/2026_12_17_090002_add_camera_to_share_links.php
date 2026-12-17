<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kamera jalan di tautan berbagi: mati secara bawaan, hanya bila admin mencentangnya (maks. 1 hari).
        Schema::table('share_links', function (Blueprint $table) {
            $table->boolean('allow_camera')->default(false)->after('branch_id');
        });
        Schema::table('share_link_logs', function (Blueprint $table) {
            $table->string('detail', 100)->nullable()->after('action');
        });
    }

    public function down(): void
    {
        Schema::table('share_link_logs', fn (Blueprint $table) => $table->dropColumn('detail'));
        Schema::table('share_links', fn (Blueprint $table) => $table->dropColumn('allow_camera'));
    }
};
