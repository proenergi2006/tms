<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Master rute baku: pasangan titik muat → tujuan, dengan jarak baku, toleransi, dan baseline BBM per rute.
        Schema::create('routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name', 160);
            $table->string('origin', 160);
            $table->string('destination', 160);
            $table->string('origin_key', 160)->index();
            $table->string('destination_key', 160)->index();
            $table->decimal('std_km', 8, 1);
            $table->unsignedSmallInteger('tolerance_pct')->default(25);
            $table->decimal('baseline_kml', 5, 2)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['origin_key', 'destination_key']);
        });

        Schema::table('trip_facts', function (Blueprint $table) {
            $table->string('origin', 160)->nullable()->after('capacity_kl');
            $table->string('destination', 160)->nullable()->after('origin');
            $table->foreignId('route_id')->nullable()->after('destination')->constrained('routes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('trip_facts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('route_id');
            $table->dropColumn(['origin', 'destination']);
        });
        Schema::dropIfExists('routes');
    }
};
