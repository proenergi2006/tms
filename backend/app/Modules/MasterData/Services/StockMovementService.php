<?php

namespace App\Modules\MasterData\Services;

use App\Modules\Maintenance\Models\WorkOrder;
use App\Modules\MasterData\Models\Sparepart;
use App\Modules\MasterData\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya jalur perubahan spareparts.stock_qty yang tercatat di
 * riwayat (stock_movements). Semua method membuka/ikut transaksi dan
 * mengunci baris sparepart (lockForUpdate) supaya stock_before/stock_after
 * konsisten walau ada perubahan paralel.
 */
class StockMovementService
{
    public function record(
        Sparepart $sparepart,
        string $type,
        int $qtyChange,
        ?int $userId = null,
        ?string $notes = null,
        ?int $workOrderId = null,
        ?int $workOrderItemId = null,
    ): StockMovement {
        return DB::transaction(function () use ($sparepart, $type, $qtyChange, $userId, $notes, $workOrderId, $workOrderItemId) {
            $locked = Sparepart::query()->lockForUpdate()->findOrFail($sparepart->id);
            $before = $locked->stock_qty;
            $after = $before + $qtyChange;

            if ($after < 0) {
                throw ValidationException::withMessages([
                    'qty' => "Stok {$locked->name} tidak mencukupi (tersisa {$before}).",
                ]);
            }

            $locked->update(['stock_qty' => $after]);
            $sparepart->stock_qty = $after;

            return StockMovement::create([
                'sparepart_id' => $locked->id,
                'type' => $type,
                'qty_change' => $qtyChange,
                'stock_before' => $before,
                'stock_after' => $after,
                'work_order_id' => $workOrderId,
                'work_order_item_id' => $workOrderItemId,
                'user_id' => $userId,
                'notes' => $notes,
            ]);
        });
    }

    /**
     * Koreksi manual ke angka absolut. Tidak mencatat apa pun kalau angka
     * sama dengan stok sekarang.
     */
    public function adjustTo(Sparepart $sparepart, int $newQty, ?int $userId, ?string $notes = null): ?StockMovement
    {
        return DB::transaction(function () use ($sparepart, $newQty, $userId, $notes) {
            $current = Sparepart::query()->lockForUpdate()->findOrFail($sparepart->id)->stock_qty;
            if ($current === $newQty) {
                return null;
            }

            return $this->record($sparepart, 'adjustment', $newQty - $current, $userId, $notes ?: 'Penyesuaian stok manual');
        });
    }

    /**
     * Hapus semua item sebuah Work Order sambil mengembalikan stok untuk
     * item yang pernah memotong stok (punya mutasi 'out' yang belum
     * dikembalikan). Item PLAN murni tidak punya mutasi, jadi aman dipanggil
     * di semua tempat yang sebelumnya memanggil $workOrder->items()->delete().
     */
    public function deleteItemsAndRestock(WorkOrder $workOrder, ?int $userId = null): void
    {
        DB::transaction(function () use ($workOrder, $userId) {
            foreach ($workOrder->items()->get() as $item) {
                $net = (int) StockMovement::query()
                    ->where('work_order_item_id', $item->id)
                    ->whereIn('type', ['out', 'return'])
                    ->sum('qty_change');

                if ($net < 0 && $item->sparepart_id) {
                    $sparepart = Sparepart::withTrashed()->find($item->sparepart_id);
                    if ($sparepart) {
                        $this->record(
                            $sparepart, 'return', -$net, $userId,
                            'Item Work Order dihapus/diganti — stok dikembalikan',
                            $workOrder->id, $item->id,
                        );
                    }
                }
            }

            $workOrder->items()->delete();
        });
    }
}
