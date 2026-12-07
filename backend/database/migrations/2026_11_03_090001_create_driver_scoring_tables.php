<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Modul Penilaian Driver (BRD Penilaian Driver, v1.0). Event bisa berasal
// dari POD PWA ('pwa') maupun perangkat vendor telematika ('vendor') —
// satu tabel, satu jalur penilaian (kebutuhan "independen vendor").
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_score_configs', function (Blueprint $table) {
            $table->id();
            $table->date('effective_from')->index();
            $table->json('settings');
            $table->string('note', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('driver_score_events', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20); // pwa | vendor
            $table->string('external_id', 150);
            $table->unsignedBigInteger('syop_driver_id')->index();
            $table->unsignedBigInteger('id_dsd')->nullable()->index();
            $table->string('no_spj', 60)->nullable();
            $table->string('plate', 20)->nullable();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('type', 50)->index();
            $table->string('category', 20);
            $table->unsignedTinyInteger('level')->default(1);
            $table->dateTime('occurred_at')->index();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('speed_kmh', 6, 1)->nullable();
            $table->json('detail')->nullable();
            $table->string('review_status', 20)->default('NEW')->index(); // NEW | VALID | FALSE_ALARM | EXCLUDED
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['source', 'external_id']);
        });

        Schema::create('driver_trip_scores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_dsd')->unique();
            $table->string('no_spj', 60)->nullable();
            $table->string('nomor_do', 60)->nullable();
            $table->string('customer', 150)->nullable();
            $table->unsignedBigInteger('syop_driver_id')->index();
            $table->string('driver_name', 150)->nullable();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('plate', 20)->nullable();
            $table->char('period', 7)->index(); // YYYY-MM (bulan trip dimulai)
            $table->dateTime('started_at')->nullable();
            $table->decimal('km', 8, 2)->default(0);
            $table->unsignedInteger('ping_count')->default(0);
            $table->json('metrics')->nullable();
            $table->json('points')->nullable();
            $table->json('scores')->nullable();
            $table->decimal('final_score', 5, 2)->nullable();
            $table->char('grade', 1)->nullable();
            $table->boolean('has_zero_tolerance')->default(false);
            $table->dateTime('computed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('driver_monthly_scores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('syop_driver_id');
            $table->char('period', 7);
            $table->string('driver_name', 150)->nullable();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedInteger('trips')->default(0);
            $table->decimal('km', 9, 2)->default(0);
            $table->json('scores')->nullable();
            $table->decimal('final_score', 5, 2)->nullable();
            $table->char('grade', 1)->nullable();
            $table->boolean('ranked')->default(false); // BR-07: km >= minimum
            $table->unsignedInteger('event_count')->default(0);
            $table->boolean('has_zero_tolerance')->default(false);
            $table->string('status', 20)->default('PROVISIONAL'); // PROVISIONAL | DRAFT | FINAL
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('finalized_at')->nullable();
            $table->dateTime('computed_at')->nullable();
            $table->timestamps();

            $table->unique(['syop_driver_id', 'period']);
            $table->index('period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_monthly_scores');
        Schema::dropIfExists('driver_trip_scores');
        Schema::dropIfExists('driver_score_events');
        Schema::dropIfExists('driver_score_configs');
    }
};
