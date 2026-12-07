<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use App\Modules\Shipment\Exports\ShipmentReportExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * GET /api/v1/shipments & /api/v1/shipments/{id} — proxy ke OSPOD (repo
 * terpisah, lihat App\Modules\Shipment\Services\ShipmentService), modul
 * "Pengiriman" TMS. Termasuk cross-reference ke tabel driver lokal +
 * branch-scoping (pola sama dengan FleetMonitoringControllerTest).
 */
class ShipmentControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $roleName, ?Branch $branch = null, bool $withPermission = true): User
    {
        $role = Role::create(['name' => $roleName]);

        if ($withPermission) {
            $permission = Permission::firstOrCreate(['name' => 'shipment.view']);
            $role->permissions()->attach($permission);
        }

        $user = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch?->id,
        ]);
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

    public function test_index_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/shipments')->assertForbidden();
    }

    public function test_index_returns_data_from_ospod(): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments*' => Http::response([
                'data' => [
                    ['id_dsd' => 36187, 'nomor_do' => 'DN/JKT/024789', 'status' => 'selesai'],
                ],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 1],
            ], 200),
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/shipments');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id_dsd', 36187);
    }

    /** Query string (status/per_page/page/search/date_from/date_to) diteruskan apa adanya ke OSPOD. */
    public function test_index_forwards_query_params_to_ospod(): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments*' => Http::response(['data' => [], 'meta' => []], 200),
        ]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments?status=open&per_page=10&page=2&search=024789&date_from=2026-06-01&date_to=2026-06-30')->assertOk();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'status=open')
                && str_contains($request->url(), 'per_page=10')
                && str_contains($request->url(), 'page=2')
                && str_contains($request->url(), 'search=024789')
                && str_contains($request->url(), 'date_from=2026-06-01')
                && str_contains($request->url(), 'date_to=2026-06-30');
        });
    }

    public function test_index_returns_502_when_ospod_unreachable(): void
    {
        Http::fake([
            '*/tms/shipments*' => Http::response(null, 500),
        ]);
        $this->configureOspod();
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments')->assertStatus(502);
    }

    public function test_index_returns_502_when_api_key_not_configured(): void
    {
        config(['services.ospod.base_url' => null, 'services.ospod.tms_api_key' => null]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments')->assertStatus(502);
    }

    public function test_show_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/shipments/36187')->assertForbidden();
    }

    public function test_show_returns_detail_with_photos_from_ospod(): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments/36187' => Http::response([
                'id_dsd' => 36187,
                'nomor_do' => 'DN/JKT/024789',
                'foto' => [
                    ['id' => 1, 'jenis_foto' => 'bongkaran', 'url' => 'http://ospod.test/storage/x.jpg'],
                ],
                'tanda_tangan' => ['nama_penerima' => 'Andi'],
            ], 200),
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/shipments/36187');

        $response->assertOk();
        $response->assertJsonCount(1, 'foto');
        $response->assertJsonPath('tanda_tangan.nama_penerima', 'Andi');
    }

    /** 404 dari OSPOD (shipment tidak ada) HARUS beda dari OSPOD unreachable (502). */
    public function test_show_returns_404_when_shipment_not_found(): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments/999999' => Http::response(['message' => 'Not Found.'], 404),
        ]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments/999999')->assertNotFound();
    }

    public function test_show_returns_502_when_ospod_unreachable(): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments/36187' => Http::response(null, 500),
        ]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments/36187')->assertStatus(502);
    }

    // -- Branch-scoping (pola sama dengan FleetMonitoringControllerTest) --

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

    public function test_index_filters_out_shipments_from_other_branches_for_branch_scoped_role(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->fakeOspodShipments([
            ['id_dsd' => 36187, 'nomor_do' => 'DN/JKT/024789', 'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG']],
        ]);

        // tim_logistik BUKAN role global — branch-scoped ke Surabaya, jadi
        // tidak boleh lihat shipment driver BAMBANG yang ada di cabang Jakarta.
        $this->actingAsRole('tim_logistik', $surabaya);

        $response = $this->getJson('/api/v1/shipments');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_index_includes_shipment_for_branch_scoped_role_in_same_branch(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->fakeOspodShipments([
            ['id_dsd' => 36187, 'nomor_do' => 'DN/JKT/024789', 'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG']],
        ]);

        $this->actingAsRole('tim_logistik', $jakarta);

        $response = $this->getJson('/api/v1/shipments');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.driver.branch.code', 'JKT');
    }

    public function test_index_hides_shipment_of_unsynced_driver_from_branch_scoped_role(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        // TIDAK ada Driver::create() — syop_driver_id 999 belum pernah sync.
        $this->fakeOspodShipments([
            ['id_dsd' => 20000, 'nomor_do' => 'DN/XXX/000001', 'driver' => ['syop_driver_id' => 999, 'nama' => 'BELUM SYNC']],
        ]);

        $this->actingAsRole('tim_logistik', $jakarta);

        $response = $this->getJson('/api/v1/shipments');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_index_includes_all_branches_for_global_role(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->fakeOspodShipments([
            ['id_dsd' => 36187, 'nomor_do' => 'DN/JKT/024789', 'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG']],
            ['id_dsd' => 36188, 'nomor_do' => 'DN/SBY/000001', 'driver' => ['syop_driver_id' => 999, 'nama' => 'BELUM SYNC']],
        ]);

        // logistik_ho — GLOBAL_ROLES di User model, tidak branch-scoped.
        $this->actingAsRole('logistik_ho', $jakarta);

        $response = $this->getJson('/api/v1/shipments');

        $response->assertOk();
        $response->assertJsonCount(2, 'data');
    }

    public function test_show_returns_404_for_shipment_of_other_branch_driver(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/shipments/36187' => Http::response([
                'id_dsd' => 36187,
                'nomor_do' => 'DN/JKT/024789',
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ], 200),
        ]);

        $this->actingAsRole('tim_logistik', $surabaya);

        // 404 (bukan 403) — tidak membocorkan keberadaan shipment cabang
        // lain, lihat ShipmentService::detail().
        $this->getJson('/api/v1/shipments/36187')->assertNotFound();
    }

    public function test_show_returns_detail_for_branch_scoped_role_in_same_branch(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/shipments/36187' => Http::response([
                'id_dsd' => 36187,
                'nomor_do' => 'DN/JKT/024789',
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ], 200),
        ]);

        $this->actingAsRole('tim_logistik', $jakarta);

        $response = $this->getJson('/api/v1/shipments/36187');

        $response->assertOk();
        $response->assertJsonPath('driver.branch.code', 'JKT');
    }

    // -- GET /shipments/{id}/audit-log --

    public function test_audit_log_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/shipments/36187/audit-log')->assertForbidden();
    }

    public function test_audit_log_returns_data_from_ospod(): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments/36187/audit-log' => Http::response([
                'data' => [
                    ['field' => 'catatan', 'old_value' => 'lama', 'new_value' => 'baru', 'recorded_at' => '2026-09-11T10:00:00Z'],
                ],
            ], 200),
            '*/tms/shipments/36187' => Http::response([
                'id_dsd' => 36187, 'nomor_do' => 'DN/JKT/024789', 'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ], 200),
        ]);
        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/shipments/36187/audit-log');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.field', 'catatan');
    }

    public function test_audit_log_returns_404_for_shipment_of_other_branch_driver(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->configureOspod();
        Http::fake([
            '*/tms/shipments/36187' => Http::response([
                'id_dsd' => 36187, 'nomor_do' => 'DN/JKT/024789', 'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG'],
            ], 200),
        ]);
        $this->actingAsRole('tim_logistik', $surabaya);

        $this->getJson('/api/v1/shipments/36187/audit-log')->assertNotFound();
    }

    public function test_audit_log_returns_404_when_shipment_not_found(): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments/999999' => Http::response(['message' => 'Not Found.'], 404),
        ]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments/999999/audit-log')->assertNotFound();
    }

    // -- GET /shipments/export — laporan bulk per periode, .xlsx/.csv --

    public function test_export_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/shipments/export')->assertForbidden();
    }

    /** Route 'shipments/export' harus dicek SEBELUM wildcard 'shipments/{id}'. */
    public function test_export_route_is_not_swallowed_by_id_wildcard(): void
    {
        Excel::fake();
        $this->fakeOspodShipments([]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments/export')->assertOk();
    }

    public function test_export_downloads_xlsx_by_default(): void
    {
        Excel::fake();
        $this->fakeOspodShipments([
            ['id_dsd' => 36187, 'nomor_do' => 'DN/JKT/024789', 'status' => 'selesai'],
        ]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments/export')->assertOk();

        Excel::assertDownloaded('laporan-pengiriman.xlsx', function (ShipmentReportExport $export) {
            return count($export->rows()) === 1 && $export->rows()[0]['nomor_do'] === 'DN/JKT/024789';
        });
    }

    public function test_export_downloads_csv_when_requested(): void
    {
        Excel::fake();
        $this->fakeOspodShipments([
            ['id_dsd' => 36187, 'nomor_do' => 'DN/JKT/024789'],
        ]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments/export?format=csv')->assertOk();

        Excel::assertDownloaded('laporan-pengiriman.csv');
    }

    /** date_from/date_to (periode tanggal muat) diteruskan ke OSPOD, sama seperti index(). */
    public function test_export_forwards_date_filters_to_ospod(): void
    {
        Excel::fake();
        $this->fakeOspodShipments([]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments/export?date_from=2026-06-01&date_to=2026-06-30')->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'date_from=2026-06-01')
            && str_contains($request->url(), 'date_to=2026-06-30'));
    }

    /** listAll() harus melipat SEMUA halaman OSPOD, bukan cuma halaman pertama. */
    public function test_export_aggregates_all_pages_from_ospod(): void
    {
        Excel::fake();
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments*' => Http::sequence()
                ->push([
                    'data' => [['id_dsd' => 1, 'nomor_do' => 'DO-1']],
                    'meta' => ['current_page' => 1, 'last_page' => 2, 'total' => 2],
                ], 200)
                ->push([
                    'data' => [['id_dsd' => 2, 'nomor_do' => 'DO-2']],
                    'meta' => ['current_page' => 2, 'last_page' => 2, 'total' => 2],
                ], 200),
        ]);
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments/export')->assertOk();

        Excel::assertDownloaded('laporan-pengiriman.xlsx', function (ShipmentReportExport $export) {
            return count($export->rows()) === 2;
        });
    }

    public function test_export_returns_502_when_ospod_unreachable(): void
    {
        Http::fake([
            '*/tms/shipments*' => Http::response(null, 500),
        ]);
        $this->configureOspod();
        $this->actingAsRole('logistik_ho');

        $this->getJson('/api/v1/shipments/export')->assertStatus(502);
    }

    private function fakeDetailWithPhoto(): void
    {
        $this->configureOspod();
        Http::fake([
            '*/tms/shipments/36187' => Http::response([
                'id_dsd' => 36187, 'nomor_do' => 'DN/JKT/024789', 'driver' => ['syop_driver_id' => 1, 'nama' => 'BAMBANG'],
                'foto' => [['id' => 1, 'jenis_foto' => 'segel', 'url' => 'http://localhost:8001/storage/pod_photos/521/a.jpg']],
                'tanda_tangan' => ['url' => 'http://localhost:8001/storage/pod_signatures/521/s.png'],
            ], 200),
            'http://ospod.test/storage/pod_photos/521/a.jpg' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    public function test_media_streams_photo_of_this_shipment_from_configured_ospod_host(): void
    {
        $this->actingAsRole('logistik_ho');
        $this->fakeDetailWithPhoto();

        $res = $this->get('/api/v1/shipments/36187/media?path=/storage/pod_photos/521/a.jpg')->assertOk();
        $this->assertSame('JPEGDATA', $res->getContent());
        $this->assertStringStartsWith('image/jpeg', $res->headers->get('Content-Type'));
    }

    public function test_media_rejects_paths_outside_this_shipment_and_unsafe_paths(): void
    {
        $this->actingAsRole('logistik_ho');
        $this->fakeDetailWithPhoto();

        $this->getJson('/api/v1/shipments/36187/media?path=/storage/pod_photos/999/lain.jpg')->assertNotFound();
        $this->getJson('/api/v1/shipments/36187/media?path=/storage/pod_photos/../../.env')->assertStatus(422);
        $this->getJson('/api/v1/shipments/36187/media?path=http://evil.test/x.jpg')->assertStatus(422);
        $this->getJson('/api/v1/shipments/36187/media?path=/etc/passwd')->assertStatus(422);
    }

    public function test_media_requires_shipment_permission(): void
    {
        $this->actingAsRole('tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/shipments/36187/media?path=/storage/pod_photos/521/a.jpg')->assertForbidden();
    }
}
