<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Platform Monitoring & Dashboard Logistik Cabang: geofence, data perangkat
// telematika (vendor-agnostik), antrian alert, fakta trip, komplain, coaching,
// shift, dan pengaturan target. Data alat vendor masuk lewat kontrak
// payload kanonik (docs/telematics-integration.md) — tabel di sini tidak
// peduli vendor mana yang dipakai.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('geofences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name', 120);
            $table->string('type', 20); // pool | depot | terminal | customer | site | rest_area
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->unsignedInteger('radius_m')->default(300);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('telematics_devices', function (Blueprint $table) {
            $table->id();
            $table->string('vendor', 40);
            $table->string('device_id', 80);
            $table->string('plate', 20)->index();
            $table->foreignId('fleet_id')->nullable()->constrained('fleets')->nullOnDelete();
            $table->dateTime('last_seen_at')->nullable();
            $table->string('camera_status', 20)->default('ok'); // ok | blocked | fault
            $table->dateTime('installed_at')->nullable();
            $table->timestamps();

            $table->unique(['vendor', 'device_id']);
        });

        Schema::create('telematics_raw_events', function (Blueprint $table) {
            $table->id();
            $table->string('vendor', 40);
            $table->string('external_id', 150);
            $table->string('kind', 20);
            $table->json('payload');
            $table->dateTime('received_at');
            $table->dateTime('processed_at')->nullable();
            $table->string('error', 300)->nullable();

            $table->unique(['vendor', 'external_id']);
        });

        Schema::create('telematics_event_maps', function (Blueprint $table) {
            $table->id();
            $table->string('vendor', 40);
            $table->string('vendor_code', 80);
            $table->string('event_type', 50);
            $table->unsignedTinyInteger('level')->nullable();
            $table->string('alert_severity', 10)->nullable(); // critical | high | medium | low | null = tanpa alert

            $table->unique(['vendor', 'vendor_code']);
        });

        Schema::create('driver_unit_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('syop_driver_id')->index();
            $table->string('plate', 20)->index();
            $table->string('device_id', 80)->nullable();
            $table->dateTime('login_at');
            $table->dateTime('logout_at')->nullable();
            $table->string('source', 20)->default('rfid'); // rfid | face | override
            $table->timestamps();
        });

        Schema::create('vehicle_positions', function (Blueprint $table) {
            $table->id();
            $table->string('plate', 20);
            $table->dateTime('recorded_at');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('speed_kmh', 6, 1)->nullable();
            $table->unsignedSmallInteger('heading')->nullable();
            $table->boolean('ignition')->nullable();

            $table->index(['plate', 'recorded_at']);
        });

        Schema::create('vehicle_states', function (Blueprint $table) {
            $table->id();
            $table->string('plate', 20)->unique();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->dateTime('last_position_at')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('speed_kmh', 6, 1)->nullable();
            $table->boolean('ignition')->nullable();
            $table->decimal('fuel_level_liters', 8, 1)->nullable();
            $table->foreignId('geofence_id')->nullable()->constrained('geofences')->nullOnDelete();
            $table->dateTime('stopped_since')->nullable();
            $table->dateTime('idle_since')->nullable(); // mesin hidup, diam
            $table->dateTime('driving_since')->nullable(); // mengemudi tanpa jeda
            $table->timestamps();
        });

        Schema::create('fuel_readings', function (Blueprint $table) {
            $table->id();
            $table->string('plate', 20);
            $table->dateTime('recorded_at');
            $table->decimal('level_liters', 8, 1)->nullable();
            $table->unsignedInteger('rpm')->nullable();
            $table->decimal('odometer_km', 10, 1)->nullable();
            $table->decimal('engine_hours', 9, 1)->nullable();

            $table->index(['plate', 'recorded_at']);
        });

        Schema::create('trip_telematics', function (Blueprint $table) {
            $table->id();
            $table->string('plate', 20);
            $table->unsignedBigInteger('id_dsd')->nullable()->index();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->decimal('distance_km', 9, 2)->nullable();
            $table->decimal('fuel_liters', 9, 2)->nullable();
            $table->unsignedInteger('idle_minutes')->nullable();
            $table->decimal('max_speed_kmh', 6, 1)->nullable();

            $table->unique(['plate', 'started_at']);
        });

        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('type', 50)->index();
            $table->string('severity', 10)->index(); // critical | high | medium | low
            $table->string('title', 200);
            $table->json('detail')->nullable();
            $table->string('source', 20)->default('system'); // system | pwa | vendor
            $table->string('plate', 20)->nullable();
            $table->unsignedBigInteger('syop_driver_id')->nullable();
            $table->string('driver_name', 150)->nullable();
            $table->unsignedBigInteger('id_dsd')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('video_url', 500)->nullable();
            $table->string('dedupe_key', 150)->nullable()->index();
            $table->string('status', 12)->default('NEW')->index(); // NEW | ACK | HANDLING | CLOSED
            $table->dateTime('occurred_at')->index();
            $table->dateTime('sla_due_at')->nullable();
            $table->dateTime('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('resolution')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->unsignedInteger('response_seconds')->nullable();
            $table->timestamps();
        });

        Schema::create('trip_facts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_dsd')->unique();
            $table->string('no_spj', 60)->nullable();
            $table->string('nomor_do', 60)->nullable();
            $table->string('customer', 150)->nullable()->index();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedBigInteger('syop_driver_id')->nullable()->index();
            $table->string('plate', 20)->nullable()->index();
            $table->unsignedSmallInteger('capacity_kl')->nullable();
            $table->dateTime('started_at')->index();
            $table->dateTime('tiba_terminal_at')->nullable();
            $table->dateTime('selesai_muat_at')->nullable();
            $table->dateTime('tiba_customer_at')->nullable();
            $table->dateTime('mulai_bongkar_at')->nullable();
            $table->dateTime('selesai_at')->nullable();
            $table->dateTime('sampai_pool_at')->nullable();
            $table->dateTime('signed_at')->nullable();
            $table->dateTime('eta_at')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->decimal('volume_muat_l', 12, 2)->nullable();
            $table->decimal('volume_realisasi_l', 12, 2)->nullable();
            $table->boolean('late_loading')->nullable();
            $table->boolean('late_arrival')->nullable();
            $table->decimal('km', 9, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('customer_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('customer_name', 150)->unique();
            $table->string('segment', 40)->nullable(); // tambang | industri | perkebunan | marine | lainnya
            $table->time('window_start')->nullable();
            $table->time('window_end')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_complaints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('customer', 150)->index();
            $table->unsignedBigInteger('id_dsd')->nullable()->index();
            $table->string('no_spj', 60)->nullable();
            $table->unsignedBigInteger('syop_driver_id')->nullable();
            $table->string('type', 30); // keterlambatan | selisih_volume | dokumen_pod | perilaku_driver | lainnya
            $table->text('description')->nullable();
            $table->string('status', 10)->default('open'); // open | closed
            $table->dateTime('reported_at');
            $table->dateTime('resolved_at')->nullable();
            $table->text('resolution')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('driver_coachings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('syop_driver_id')->index();
            $table->string('driver_name', 150)->nullable();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->char('period', 7)->nullable();
            $table->string('reason', 300);
            $table->date('due_date');
            $table->string('status', 10)->default('OPEN'); // OPEN | DONE | OVERDUE
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->text('result')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('monitoring_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('name', 60);
            $table->time('start_time');
            $table->time('end_time');
            $table->timestamps();
        });

        Schema::create('shift_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_id')->constrained('monitoring_shifts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            $table->timestamps();

            $table->unique(['shift_id', 'user_id', 'date']);
        });

        Schema::create('dashboard_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->json('value');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['dashboard_settings', 'shift_assignments', 'monitoring_shifts', 'driver_coachings', 'customer_complaints', 'customer_profiles', 'trip_facts', 'alerts', 'trip_telematics', 'fuel_readings', 'vehicle_states', 'vehicle_positions', 'driver_unit_sessions', 'telematics_event_maps', 'telematics_raw_events', 'telematics_devices', 'geofences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
