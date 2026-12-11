<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use App\Modules\Shipment\Exports\SlaReportExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * GET /reports/sla & /reports/sla/export — rekap keterlambatan loading/tiba
 * per driver, agregasi murni dari field sla (lihat ShipmentResource::sla)
 * yang sudah ada di data shipment 'selesai' (lihat SlaReportController).
 */
class SlaReportControllerTest extends TestCase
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

    private function shipment(int $idDsd, array $sla, array $overrides = []): array
    {
        return array_merge([
            'id_dsd' => $idDsd,
            'status' => 'selesai',
            'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            'sla' => $sla,
        ], $overrides);
    }

    public function test_index_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/reports/sla')->assertForbidden();
    }

    public function test_index_aggregates_multiple_shipments_per_driver(): void
    {
        $this->fakeOspodShipments([
            $this->shipment(1, [
                'selisih_loading_menit' => 20, 'terlambat_loading' => true,
                'selisih_tiba_menit' => -5, 'terlambat_tiba' => false,
            ]),
            $this->shipment(2, [
                'selisih_loading_menit' => -10, 'terlambat_loading' => false,
                'selisih_tiba_menit' => 30, 'terlambat_tiba' => true,
            ]),
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/reports/sla');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.driver_nama', 'BAMBANG');
        $response->assertJsonPath('data.0.shipment_count', 2);
        $response->assertJsonPath('data.0.loading_evaluated_count', 2);
        $response->assertJsonPath('data.0.late_loading_count', 1);
        $response->assertJsonPath('data.0.avg_selisih_loading_menit', 5);
        $response->assertJsonPath('data.0.tiba_evaluated_count', 2);
        $response->assertJsonPath('data.0.late_tiba_count', 1);
        $response->assertJsonPath('data.0.avg_selisih_tiba_menit', 12.5);
        // 2 dari 4 leg (loading+tiba) terlambat = 50%.
        $response->assertJsonPath('data.0.late_percent', 50);
    }

    public function test_index_excludes_shipments_without_sla_data_from_average(): void
    {
        $this->fakeOspodShipments([
            $this->shipment(1, [
                'selisih_loading_menit' => null, 'terlambat_loading' => null,
                'selisih_tiba_menit' => null, 'terlambat_tiba' => null,
            ]),
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/reports/sla');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.shipment_count', 1);
        $response->assertJsonPath('data.0.loading_evaluated_count', 0);
        $response->assertJsonPath('data.0.avg_selisih_loading_menit', null);
        $response->assertJsonPath('data.0.late_percent', null);
    }

    public function test_index_sorts_worst_late_percent_first(): void
    {
        $this->fakeOspodShipments([
            $this->shipment(1, [
                'selisih_loading_menit' => 5, 'terlambat_loading' => true,
                'selisih_tiba_menit' => -5, 'terlambat_tiba' => false,
            ], ['driver' => ['syop_driver_id' => 691, 'nama' => 'DRIVER RENDAH']]),
            $this->shipment(2, [
                'selisih_loading_menit' => 60, 'terlambat_loading' => true,
                'selisih_tiba_menit' => 90, 'terlambat_tiba' => true,
            ], ['driver' => ['syop_driver_id' => 692, 'nama' => 'DRIVER TINGGI']]),
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/reports/sla');

        $response->assertOk();
        $response->assertJsonPath('data.0.driver_nama', 'DRIVER TINGGI');
        $response->assertJsonPath('data.1.driver_nama', 'DRIVER RENDAH');
    }

    public function test_index_forwards_date_filters_and_selesai_status_to_ospod(): void
    {
        $this->fakeOspodShipments([]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/reports/sla?date_from=2026-06-01&date_to=2026-06-30')->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'status=selesai')
            && str_contains($request->url(), 'date_from=2026-06-01')
            && str_contains($request->url(), 'date_to=2026-06-30'));
    }

    public function test_index_returns_502_when_ospod_unreachable(): void
    {
        Http::fake(['*/tms/shipments*' => Http::response(null, 500)]);
        $this->configureOspod();
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/reports/sla')->assertStatus(502);
    }

    public function test_export_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/reports/sla/export')->assertForbidden();
    }

    public function test_export_downloads_xlsx_by_default(): void
    {
        Excel::fake();
        $this->fakeOspodShipments([
            $this->shipment(1, [
                'selisih_loading_menit' => 20, 'terlambat_loading' => true,
                'selisih_tiba_menit' => null, 'terlambat_tiba' => null,
            ]),
        ]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/reports/sla/export')->assertOk();

        Excel::assertDownloaded('laporan-sla-pengiriman.xlsx', function (SlaReportExport $export) {
            return count($export->rows()) === 1 && $export->rows()[0]['driver_nama'] === 'BAMBANG';
        });
    }

    public function test_export_downloads_csv_when_requested(): void
    {
        Excel::fake();
        $this->fakeOspodShipments([]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/reports/sla/export?format=csv')->assertOk();

        Excel::assertDownloaded('laporan-sla-pengiriman.csv');
    }

    public function test_index_scopes_to_branch_for_branch_scoped_role(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif',
        ]);

        $this->fakeOspodShipments([
            $this->shipment(1, [
                'selisih_loading_menit' => 20, 'terlambat_loading' => true,
                'selisih_tiba_menit' => null, 'terlambat_tiba' => null,
            ]),
        ]);
        $this->actingAsRole('tim_logistik', $surabaya);

        $response = $this->getJson('/api/v1/reports/sla');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }
}
