<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kondisi perangkat telematika dan kapasitas tangki dari status kendaraan McEasy.
        Schema::table('vehicle_states', function (Blueprint $table) {
            $table->unsignedTinyInteger('device_battery')->nullable();
            $table->unsignedTinyInteger('device_signal')->nullable();
            $table->decimal('fuel_capacity_liters', 8, 1)->nullable();
            $table->timestamp('device_info_at')->nullable();
        });

        // Odometer harian dari telematika (McEasy GET /odometers); terpisah dari isian manual di log BBM.
        Schema::create('fleet_odometer_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fleet_id')->constrained('fleets')->cascadeOnDelete();
            $table->date('reading_date');
            $table->decimal('odometer_km', 12, 3);
            $table->string('source', 20)->default('mceasy');
            $table->timestamps();
            $table->unique(['fleet_id', 'reading_date', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fleet_odometer_readings');
        Schema::table('vehicle_states', function (Blueprint $table) {
            $table->dropColumn(['device_battery', 'device_signal', 'fuel_capacity_liters', 'device_info_at']);
        });
    }
};
