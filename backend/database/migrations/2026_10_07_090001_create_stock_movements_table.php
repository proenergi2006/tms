<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sparepart_id')->constrained('spareparts')->cascadeOnDelete();
            // initial = saldo awal, out = dipakai di WO, return = dikembalikan
            // (item WO dihapus/diganti), adjustment = koreksi manual.
            $table->enum('type', ['initial', 'out', 'return', 'adjustment']);
            // Perubahan bertanda: negatif = stok berkurang, positif = bertambah.
            $table->integer('qty_change');
            $table->integer('stock_before');
            $table->integer('stock_after');
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->nullOnDelete();
            $table->unsignedBigInteger('work_order_item_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['sparepart_id', 'created_at']);
            $table->index('work_order_item_id');
        });

        // Backfill: riwayat sebelum fitur ini tidak bisa direkonstruksi, jadi
        // stok saat ini dicatat sebagai satu mutasi saldo awal per sparepart.
        $now = now();
        DB::table('spareparts')->orderBy('id')->chunkById(500, function ($rows) use ($now) {
            DB::table('stock_movements')->insert($rows->map(fn ($s) => [
                'sparepart_id' => $s->id,
                'type' => 'initial',
                'qty_change' => $s->stock_qty,
                'stock_before' => 0,
                'stock_after' => $s->stock_qty,
                'notes' => 'Saldo awal (backfill saat fitur riwayat stok diaktifkan)',
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
