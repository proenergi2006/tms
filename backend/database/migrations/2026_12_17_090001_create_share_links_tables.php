<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tautan berbagi Control Tower (lihat-saja, tanpa login). Token dan PIN hanya disimpan sebagai hash.
        Schema::create('share_links', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->string('pin_hash');
            $table->string('label', 100);
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamp('last_opened_at')->nullable();
            // Satu PIN = satu orang: hanya satu sesi aktif; PIN salah berulang mengunci tautan sementara.
            $table->string('session_hash', 64)->nullable();
            $table->timestamp('session_seen_at')->nullable();
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamps();
        });

        Schema::create('share_link_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('share_link_id')->constrained('share_links')->cascadeOnDelete();
            $table->string('action', 20); // unlock | wrong_pin | locked | busy
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 200)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('share_link_logs');
        Schema::dropIfExists('share_links');
    }
};
