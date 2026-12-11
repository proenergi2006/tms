<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use App\Modules\MasterData\Models\Sparepart;
use App\Modules\MasterData\Models\StockMovement;
use App\Modules\MasterData\Models\Warehouse;
use App\Modules\MasterData\Services\StockMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Riwayat stok sparepart (stock_movements): saldo awal saat create,
 * penyesuaian manual saat update, mutasi out/return lewat service, dan
 * branch-scoping endpoint riwayat.
 */
class StockMovementTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $roleName, ?Branch $branch = null): User
    {
        $role = Role::create(['name' => $roleName]);
        foreach (['master-data.view', 'sparepart.manage', 'stock-history.view'] as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name]));
        }
        $user = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch?->id]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function payload(Warehouse $warehouse, array $extra = []): array
    {
        return array_merge(['name' => 'Oli X', 'warehouse_id' => $warehouse->id], $extra);
    }

    public function test_create_records_initial_balance(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $warehouse = Warehouse::create(['name' => 'Gudang JKT', 'branch_id' => $branch->id]);
        $this->actingAsRole('admin_sistem');

        $id = $this->postJson('/api/v1/spareparts', $this->payload($warehouse, ['stock_qty' => 10]))
            ->assertCreated()->json('data.id');

        $this->assertSame(10, Sparepart::find($id)->stock_qty);
        $this->assertDatabaseHas('stock_movements', [
            'sparepart_id' => $id, 'type' => 'initial', 'qty_change' => 10, 'stock_before' => 0, 'stock_after' => 10,
        ]);
    }

    public function test_update_stock_records_adjustment_only_when_changed(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $warehouse = Warehouse::create(['name' => 'Gudang JKT', 'branch_id' => $branch->id]);
        $this->actingAsRole('admin_sistem');
        $id = $this->postJson('/api/v1/spareparts', $this->payload($warehouse, ['stock_qty' => 10]))->json('data.id');

        // Angka sama -> tidak ada mutasi baru.
        $this->putJson("/api/v1/spareparts/{$id}", $this->payload($warehouse, ['stock_qty' => 10]))->assertOk();
        $this->assertSame(1, StockMovement::where('sparepart_id', $id)->count());

        $this->putJson("/api/v1/spareparts/{$id}", $this->payload($warehouse, ['stock_qty' => 4, 'stock_note' => 'Stock opname']))->assertOk();
        $this->assertSame(4, Sparepart::find($id)->stock_qty);
        $this->assertDatabaseHas('stock_movements', [
            'sparepart_id' => $id, 'type' => 'adjustment', 'qty_change' => -6,
            'stock_before' => 10, 'stock_after' => 4, 'notes' => 'Stock opname',
        ]);

        $this->getJson("/api/v1/spareparts/{$id}/stock-movements")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.type', 'adjustment');
        $this->getJson("/api/v1/spareparts/{$id}/stock-movements?type=initial")->assertJsonCount(1, 'data');
    }

    public function test_service_out_rejects_insufficient_stock_and_leaves_no_trace(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $warehouse = Warehouse::create(['name' => 'Gudang JKT', 'branch_id' => $branch->id]);
        $sparepart = Sparepart::create(['sku' => 'SP-JKT-00001', 'name' => 'Ban', 'warehouse_id' => $warehouse->id, 'stock_qty' => 2]);

        try {
            app(StockMovementService::class)->record($sparepart, 'out', -3);
            $this->fail('Seharusnya ValidationException');
        } catch (ValidationException) {
        }

        $this->assertSame(2, $sparepart->fresh()->stock_qty);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_history_endpoint_is_branch_scoped(): void
    {
        $jkt = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $sby = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        $sbyWarehouse = Warehouse::create(['name' => 'Gudang SBY', 'branch_id' => $sby->id]);
        $sparepart = Sparepart::create(['sku' => 'SP-SBY-00001', 'name' => 'Ban', 'warehouse_id' => $sbyWarehouse->id]);

        $this->actingAsRole('kepala_pool', $jkt);

        $this->getJson("/api/v1/spareparts/{$sparepart->id}/stock-movements")->assertForbidden();
        $this->get("/api/v1/spareparts/{$sparepart->id}/stock-movements/export")->assertForbidden();
    }
}
