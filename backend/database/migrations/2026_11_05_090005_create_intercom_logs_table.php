<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Jejak audit intercom control tower → speaker kabin (siapa bicara ke unit mana, kapan, apa hasilnya).
        Schema::create('intercom_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('plate', 20)->index();
            $table->string('kind', 12); // voice (pesan suara/TTS) | talk (bicara langsung)
            $table->string('text', 200)->nullable();
            $table->unsignedInteger('seconds')->nullable();
            $table->string('result', 12); // sent | failed | demo | unavailable
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intercom_logs');
    }
};
