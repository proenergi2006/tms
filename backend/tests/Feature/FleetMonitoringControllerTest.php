<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Fleet\Models\Fleet;
use App\Modules\Fleet\Models\FleetLegalDoc;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * GET /api/v1/fleet-monitoring/positions — proxy ke OSPOD (repo terpisah,
 * lihat App\Modules\FleetMonitoring\Services\FleetMonitoringService),
 * dengan cross-reference ke tabel driver lokal + branch-scoping.
 */
class FleetMonitoringControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(string $roleName, ?Branch $branch = null, bool $withPermission = true): User
    {
        $role = Role::create(['name' => $roleName]);

        if ($withPermission) {
            $permission = Permission::firstOrCreate(['name' => 'fleet-monitoring.view']);
            $role->permissions()->attach($permission);
        }

        $user = User::factory()->create([
            'role_id' => $role->id,
            'branch_id' => $branch?->id,
        ]);

        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function fakeOspodResponse(array $data): void
    {
        Http::fake([
            '*/tms/fleet-positions' => Http::response(['data' => $data], 200),
        ]);
        config([
            'services.ospod.base_url' => 'http://ospod.test/api',
            'services.ospod.tms_api_key' => 'fake-key',
        ]);
    }

    public function test_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/fleet-monitoring/positions')->assertForbidden();
    }

    public function test_returns_positions_from_ospod_for_global_role(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691,
            'name' => 'BAMBANG',
            'branch_id' => $branch->id,
            'status' => 'aktif',
        ]);
        $this->fakeOspodResponse([
            [
                'id_dsd' => 15301,
                'nomor_do' => 'DN/JKT/005391',
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '08123'],
                'status' => 'tiba_terminal',
                'latitude' => '-6.1600000',
                'longitude' => '106.8600000',
                'recorded_at' => now()->toIso8601String(),
                'source' => 'live',
            ],
        ]);

        // logistik_ho — GLOBAL_ROLES di User model, tidak branch-scoped
        // walau punya branch_id.
        $this->actingAsRole('logistik_ho', $branch);

        $response = $this->getJson('/api/v1/fleet-monitoring/positions');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.driver.branch.code', 'JKT');
        $response->assertJson(['ospod_reachable' => true]);
    }

    /**
     * Role branch-scoped (tim_logistik dkk, lihat User::isBranchScoped())
     * hanya boleh lihat driver di cabangnya sendiri — driver dari cabang
     * lain harus disaring, bukan cuma ditampilkan read-only.
     */
    public function test_filters_out_drivers_from_other_branches_for_branch_scoped_role(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->fakeOspodResponse([
            [
                'id_dsd' => 15301,
                'nomor_do' => 'DN/JKT/005391',
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '08123'],
                'status' => 'tiba_terminal',
                'latitude' => '-6.16',
                'longitude' => '106.86',
                'recorded_at' => now()->toIso8601String(),
                'source' => 'live',
            ],
        ]);

        // tim_logistik BUKAN role global — branch-scoped ke Surabaya, jadi
        // tidak boleh lihat driver BAMBANG yang ada di cabang Jakarta.
        $this->actingAsRole('tim_logistik', $surabaya);

        $response = $this->getJson('/api/v1/fleet-monitoring/positions');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_includes_driver_for_branch_scoped_role_in_same_branch(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);

        $this->fakeOspodResponse([
            [
                'id_dsd' => 15301,
                'nomor_do' => 'DN/JKT/005391',
                'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '08123'],
                'status' => 'tiba_terminal',
                'latitude' => '-6.16',
                'longitude' => '106.86',
                'recorded_at' => now()->toIso8601String(),
                'source' => 'live',
            ],
        ]);

        $this->actingAsRole('tim_logistik', $jakarta);

        $response = $this->getJson('/api/v1/fleet-monitoring/positions');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
    }

    /**
     * Driver yang belum ke-sync ke tabel driver lokal TMS (branch tidak
     * diketahui) DISEMBUNYIKAN dari role branch-scoped — lebih aman
     * menyembunyikan daripada salah bocorkan lintas cabang.
     */
    public function test_hides_unsynced_driver_from_branch_scoped_role(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        // TIDAK ada Driver::create() — syop_driver_id 999 belum pernah sync.
        $this->fakeOspodResponse([
            [
                'id_dsd' => 20000,
                'nomor_do' => 'DN/XXX/000001',
                'driver' => ['syop_driver_id' => 999, 'nama' => 'BELUM SYNC', 'no_telepon' => '08999'],
                'status' => 'mulai',
                'latitude' => '-6.1',
                'longitude' => '106.8',
                'recorded_at' => now()->toIso8601String(),
                'source' => 'live',
            ],
        ]);

        $this->actingAsRole('tim_logistik', $jakarta);

        $response = $this->getJson('/api/v1/fleet-monitoring/positions');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_reports_ospod_unreachable_gracefully(): void
    {
        Http::fake([
            '*/tms/fleet-positions' => Http::response(null, 500),
        ]);
        config([
            'services.ospod.base_url' => 'http://ospod.test/api',
            'services.ospod.tms_api_key' => 'fake-key',
        ]);

        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/fleet-monitoring/positions');

        $response->assertOk();
        $response->assertJson(['data' => [], 'ospod_reachable' => false]);
    }

    public function test_reports_unreachable_when_api_key_not_configured(): void
    {
        config(['services.ospod.base_url' => null, 'services.ospod.tms_api_key' => null]);

        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/fleet-monitoring/positions');

        $response->assertOk();
        $response->assertJson(['data' => [], 'ospod_reachable' => false]);
    }

    /**
     * GET /api/v1/fleet-monitoring/active-risks — sama sumber data dengan
     * positions(), tapi cuma posisi dengan minimal satu isu (dokumen
     * kendaraan atau SIM driver sendiri kedaluwarsa/akan habis) yang
     * dikembalikan.
     */
    private function fakePosition(array $overrides = []): array
    {
        return array_merge([
            'id_dsd' => 15301,
            'nomor_do' => 'DN/JKT/005391',
            'kendaraan_plat' => 'B 9123 PE',
            'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '08123'],
            'status' => 'tiba_terminal',
            'latitude' => '-6.16',
            'longitude' => '106.86',
            'recorded_at' => now()->toIso8601String(),
            'source' => 'live',
        ], $overrides);
    }

    public function test_active_risks_rejects_user_without_permission(): void
    {
        $this->actingAsRole('driver_tanpa_izin', withPermission: false);

        $this->getJson('/api/v1/fleet-monitoring/active-risks')->assertForbidden();
    }

    public function test_active_risks_excludes_position_with_no_issues(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $branch->id, 'status' => 'aktif',
            'license_expiry' => now()->addYear()->toDateString(),
        ]);
        $fleet = Fleet::create(['plate_number' => 'B 9123 PE', 'fleet_type' => 'Tangki', 'branch_id' => $branch->id, 'status' => 'aktif']);
        FleetLegalDoc::create(['fleet_id' => $fleet->id, 'doc_type' => 'STNK', 'expiry_date' => now()->addYear()->toDateString()]);

        $this->fakeOspodResponse([$this->fakePosition()]);
        $this->actingAsRole('logistik_ho', $branch);

        $response = $this->getJson('/api/v1/fleet-monitoring/active-risks');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_active_risks_includes_position_with_expired_vehicle_document(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $branch->id, 'status' => 'aktif',
            'license_expiry' => now()->addYear()->toDateString(),
        ]);
        $fleet = Fleet::create(['plate_number' => 'B 9123 PE', 'fleet_type' => 'Tangki', 'branch_id' => $branch->id, 'status' => 'aktif']);
        FleetLegalDoc::create(['fleet_id' => $fleet->id, 'doc_type' => 'KIR', 'expiry_date' => now()->subDays(3)->toDateString()]);

        $this->fakeOspodResponse([$this->fakePosition()]);
        $this->actingAsRole('logistik_ho', $branch);

        $response = $this->getJson('/api/v1/fleet-monitoring/active-risks');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.kendaraan_plat', 'B 9123 PE');
        $response->assertJsonPath('data.0.vehicle_issues.0.doc_type', 'KIR');
        $response->assertJsonPath('data.0.vehicle_issues.0.is_expired', true);
        $response->assertJsonPath('data.0.license_issue', null);
    }

    public function test_active_risks_includes_position_with_expiring_driver_license(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $branch->id, 'status' => 'aktif',
            'license_expiry' => now()->addDays(10)->toDateString(),
        ]);
        $fleet = Fleet::create(['plate_number' => 'B 9123 PE', 'fleet_type' => 'Tangki', 'branch_id' => $branch->id, 'status' => 'aktif']);
        FleetLegalDoc::create(['fleet_id' => $fleet->id, 'doc_type' => 'STNK', 'expiry_date' => now()->addYear()->toDateString()]);

        $this->fakeOspodResponse([$this->fakePosition()]);
        $this->actingAsRole('logistik_ho', $branch);

        $response = $this->getJson('/api/v1/fleet-monitoring/active-risks');

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.vehicle_issues', []);
        $response->assertJsonPath('data.0.license_issue.is_expired', false);
    }

    public function test_active_risks_excludes_position_without_matching_fleet(): void
    {
        $branch = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $branch->id, 'status' => 'aktif',
            'license_expiry' => now()->addYear()->toDateString(),
        ]);
        // TIDAK ada Fleet dengan plat ini — belum terdaftar di TMS.

        $this->fakeOspodResponse([$this->fakePosition()]);
        $this->actingAsRole('logistik_ho', $branch);

        $response = $this->getJson('/api/v1/fleet-monitoring/active-risks');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_active_risks_respects_branch_scoping(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'Surabaya']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif',
            'license_expiry' => now()->subDays(1)->toDateString(),
        ]);

        $this->fakeOspodResponse([$this->fakePosition()]);
        $this->actingAsRole('tim_logistik', $surabaya);

        $response = $this->getJson('/api/v1/fleet-monitoring/active-risks');

        $response->assertOk();
        $response->assertJsonCount(0, 'data');
    }

    public function test_active_risks_reports_ospod_unreachable_gracefully(): void
    {
        Http::fake(['*/tms/fleet-positions' => Http::response(null, 500)]);
        config(['services.ospod.base_url' => 'http://ospod.test/api', 'services.ospod.tms_api_key' => 'fake-key']);

        $this->actingAsRole('logistik_ho');

        $response = $this->getJson('/api/v1/fleet-monitoring/active-risks');

        $response->assertOk();
        $response->assertJson(['data' => [], 'ospod_reachable' => false]);
    }
}
