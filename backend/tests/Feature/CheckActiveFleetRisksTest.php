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
 * pod:check-active-fleet-risks — dorong notifikasi ke Tim Logistik untuk
 * driver aktif dengan dokumen kendaraan/SIM kedaluwarsa atau akan habis
 * (lihat CheckActiveFleetRisks & FleetMonitoringService::activeFleetRisks).
 */
class CheckActiveFleetRisksTest extends TestCase
{
    use RefreshDatabase;

    private function configureOspod(): void
    {
        config([
            'services.ospod.base_url' => 'http://ospod.test/api',
            'services.ospod.tms_api_key' => 'fake-key',
        ]);
    }

    private function timLogistikUser(Branch $branch): User
    {
        $role = Role::create(['name' => 'tim_logistik']);
        $permission = Permission::firstOrCreate(['name' => 'fleet-monitoring.view']);
        $role->permissions()->attach($permission);

        return User::factory()->create(['role_id' => $role->id, 'branch_id' => $branch->id]);
    }

    private function fakePosition(array $overrides = []): array
    {
        return array_merge([
            'id_dsd' => 1,
            'nomor_do' => 'DO/1',
            'kendaraan_plat' => 'B 9123 PE',
            'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111'],
            'status' => 'mulai',
            'is_insufficient_rest' => false,
            'harsh_driving_events' => [],
            'is_excessive_driving_today' => false,
        ], $overrides);
    }

    public function test_notifies_for_expired_vehicle_document(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif',
            'license_expiry' => now()->addYear()->toDateString(),
        ]);
        $fleet = Fleet::create(['plate_number' => 'B 9123 PE', 'fleet_type' => 'Tangki', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        FleetLegalDoc::create(['fleet_id' => $fleet->id, 'doc_type' => 'KIR', 'expiry_date' => now()->subDays(3)->toDateString()]);
        $user = $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/fleet-positions' => Http::response(['data' => [$this->fakePosition()]], 200)]);

        $this->artisan('pod:check-active-fleet-risks')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'type' => 'pod_fleet_risk_vehicle',
        ]);
    }

    public function test_notifies_for_expiring_driver_license(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif',
            'license_expiry' => now()->addDays(10)->toDateString(),
        ]);
        $fleet = Fleet::create(['plate_number' => 'B 9123 PE', 'fleet_type' => 'Tangki', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        FleetLegalDoc::create(['fleet_id' => $fleet->id, 'doc_type' => 'STNK', 'expiry_date' => now()->addYear()->toDateString()]);
        $user = $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/fleet-positions' => Http::response(['data' => [$this->fakePosition()]], 200)]);

        $this->artisan('pod:check-active-fleet-risks')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'type' => 'pod_fleet_risk_license',
        ]);
    }

    public function test_does_not_duplicate_notification_within_remind_window(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif',
            'license_expiry' => now()->subDays(1)->toDateString(),
        ]);
        $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/fleet-positions' => Http::response(['data' => [$this->fakePosition()]], 200)]);

        $this->artisan('pod:check-active-fleet-risks')->assertExitCode(0);
        $this->artisan('pod:check-active-fleet-risks')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_does_not_notify_when_no_issues_present(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create([
            'syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif',
            'license_expiry' => now()->addYear()->toDateString(),
        ]);
        $fleet = Fleet::create(['plate_number' => 'B 9123 PE', 'fleet_type' => 'Tangki', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        FleetLegalDoc::create(['fleet_id' => $fleet->id, 'doc_type' => 'STNK', 'expiry_date' => now()->addYear()->toDateString()]);
        $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake(['*/tms/fleet-positions' => Http::response(['data' => [$this->fakePosition()]], 200)]);

        $this->artisan('pod:check-active-fleet-risks')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_skips_gracefully_when_ospod_unreachable(): void
    {
        $this->configureOspod();
        Http::fake(['*/tms/fleet-positions' => Http::response(null, 500)]);

        $this->artisan('pod:check-active-fleet-risks')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 0);
    }
}
