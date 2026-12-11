<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use App\Modules\Shipment\Exports\FuelLossReportExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * GET /reports/fuel-losses & /reports/fuel-losses/export — rekap losses/susut
 * BBM per driver, agregasi murni dari data shipment 'selesai' yang sudah ada
 * (lihat FuelLossReportController).
 */
class FuelLossReportControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $roleName, ?Branch $branch = null, bool $withPermission = true): User
    {
        $role = Role::create(['name' => $roleName]);

        if ($withPermission) {
            $permission = Permission::firstOrCreate(['name' => 'logistics-report.view']);
            $role->permissions()->attach($permission);
        }

        $user = User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch?->id]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function configureOspod(): void
    {
        config([
            'services.ospod.base_url' => 'http://ospod.test/api',
            'services.ospod.tms_api_key' => 'fake-key',
        ]);
    }

    private function fakeOspodShipments(array $items): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments*' => Http::response([
                'data' => $items,
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => count($items)],
            ], 200),
        ]);
    }

    public function test_index_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/reports/fuel-losses')->assertForbidden();
    }

    public function test_index_aggregates_multiple_shipments_per_driver(): void
    {
        $this->fakeOspodShipments([
            [
                'id_dsd' => 1, 'status' => 'selesai',
                'volume_muatan_liter' => 8000, 'realisasi_volume_liter' => 7950,
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ],
            [
                'id_dsd' => 2, 'status' => 'selesai',
                'volume_muatan_liter' => 5000, 'realisasi_volume_liter' => 4980,
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ],
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/reports/fuel-losses');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.driver_nama', 'BAMBANG');
        $response->assertJsonPath('data.0.shipment_count', 2);
        $response->assertJsonPath('data.0.total_muatan_liter', 13000);
        $response->assertJsonPath('data.0.total_realisasi_liter', 12930);
        $response->assertJsonPath('data.0.total_selisih_liter', -70);
    }

    public function test_index_excludes_shipments_missing_realization(): void
    {
        $this->fakeOspodShipments([
            [
                'id_dsd' => 1, 'status' => 'selesai',
                'volume_muatan_liter' => 8000, 'realisasi_volume_liter' => null,
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ],
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/reports/fuel-losses');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_index_sorts_worst_losses_first(): void
    {
        $this->fakeOspodShipments([
            [
                'id_dsd' => 1, 'status' => 'selesai',
                'volume_muatan_liter' => 8000, 'realisasi_volume_liter' => 7990,
                'driver' => ['syop_driver_id' => 691, 'nama' => 'DRIVER KECIL'],
            ],
            [
                'id_dsd' => 2, 'status' => 'selesai',
                'volume_muatan_liter' => 8000, 'realisasi_volume_liter' => 7800,
                'driver' => ['syop_driver_id' => 692, 'nama' => 'DRIVER BESAR'],
            ],
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/reports/fuel-losses');

        $response->assertOk();
        $response->assertJsonPath('data.0.driver_nama', 'DRIVER BESAR');
        $response->assertJsonPath('data.1.driver_nama', 'DRIVER KECIL');
    }

    public function test_index_computes_loss_percent(): void
    {
        $this->fakeOspodShipments([
            [
                'id_dsd' => 1, 'status' => 'selesai',
                'volume_muatan_liter' => 10000, 'realisasi_volume_liter' => 9900,
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ],
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/reports/fuel-losses');

        $response->assertOk();
        // PHP json_encode menulis float bulat tanpa titik desimal
        // (-1.0 -> -1), jadi dibandingkan sebagai int di sini.
        $response->assertJsonPath('data.0.loss_percent', -1);
    }

    public function test_index_forwards_date_filters_and_selesai_status_to_ospod(): void
    {
        $this->fakeOspodShipments([]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/reports/fuel-losses?date_from=2026-06-01&date_to=2026-06-30')->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'status=selesai')
            && str_contains($request->url(), 'date_from=2026-06-01')
            && str_contains($request->url(), 'date_to=2026-06-30'));
    }

    public function test_index_returns_502_when_ospod_unreachable(): void
    {
        Http::fake(['*/tms/shipments*' => Http::response(null, 500)]);
        $this->configureOspod();
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/reports/fuel-losses')->assertStatus(502);
    }

    public function test_export_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/reports/fuel-losses/export')->assertForbidden();
    }

    public function test_export_downloads_xlsx_by_default(): void
    {
        Excel::fake();
        $this->fakeOspodShipments([
            [
                'id_dsd' => 1, 'status' => 'selesai',
                'volume_muatan_liter' => 8000, 'realisasi_volume_liter' => 7950,
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ],
        ]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/reports/fuel-losses/export')->assertOk();

        Excel::assertDownloaded('laporan-losses-bbm.xlsx', function (FuelLossReportExport $export) {
            return count($export->rows()) === 1 && $export->rows()[0]['driver_nama'] === 'BAMBANG';
        });
    }

    public function test_export_downloads_csv_when_requested(): void
    {
        Excel::fake();
        $this->fakeOspodShipments([]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/reports/fuel-losses/export?format=csv')->assertOk();

        Excel::assertDownloaded('laporan-losses-bbm.csv');
    }

    public function test_index_scopes_to_branch_for_branch_scoped_role(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif',
        ]);

        $this->fakeOspodShipments([
            [
                'id_dsd' => 1, 'status' => 'selesai',
                'volume_muatan_liter' => 8000, 'realisasi_volume_liter' => 7950,
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ],
        ]);
        $this->actingAsRole('tim_logistik', $surabaya);

        $response = $this->getJson('/api/v1/reports/fuel-losses');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }
}
