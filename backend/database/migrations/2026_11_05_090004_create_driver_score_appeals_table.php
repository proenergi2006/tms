<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Banding driver atas sebuah event penilaian (BRD: hak sanggah). Satu banding per event.
        Schema::create('driver_score_appeals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained('driver_score_events')->cascadeOnDelete();
            $table->unsignedBigInteger('syop_driver_id')->index();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->text('reason');
            $table->string('status', 12)->default('PENDING')->index(); // PENDING | ACCEPTED | REJECTED
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decision_note')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_score_appeals');
    }
};
