<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\MasterData\Models\Branch;
use App\Modules\MasterData\Models\Driver;
use App\Modules\MasterData\Models\Permission;
use App\Modules\MasterData\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * pod:check-behavior-alerts — dorong notifikasi ke Tim Logistik untuk
 * sinyal perilaku bermasalah dari OSPOD (lihat CheckDriverBehaviorAlerts).
 */
class CheckDriverBehaviorAlertsTest extends TestCase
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

    public function test_notifies_tim_logistik_for_insufficient_rest(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $user = $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake([
            '*/tms/fleet-positions' => Http::response(['data' => [
                [
                    'id_dsd' => 1, 'nomor_do' => 'DO/1',
                    'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111'],
                    'status' => 'mulai', 'is_insufficient_rest' => true, 'harsh_driving_events' => [], 'is_excessive_driving_today' => false,
                ],
            ]], 200),
        ]);

        $this->artisan('pod:check-behavior-alerts')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'type' => 'pod_behavior_rest',
        ]);
    }

    public function test_notifies_for_harsh_driving_events(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $user = $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake([
            '*/tms/fleet-positions' => Http::response(['data' => [
                [
                    'id_dsd' => 1, 'nomor_do' => 'DO/1',
                    'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111'],
                    'status' => 'mulai', 'is_insufficient_rest' => false,
                    'harsh_driving_events' => [['type' => 'pengereman']], 'is_excessive_driving_today' => false,
                ],
            ]], 200),
        ]);

        $this->artisan('pod:check-behavior-alerts')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'type' => 'pod_behavior_harsh',
        ]);
    }

    public function test_notifies_for_excessive_driving_today(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $user = $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake([
            '*/tms/fleet-positions' => Http::response(['data' => [
                [
                    'id_dsd' => 1, 'nomor_do' => 'DO/1',
                    'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111'],
                    'status' => 'mulai', 'is_insufficient_rest' => false,
                    'harsh_driving_events' => [], 'is_excessive_driving_today' => true,
                ],
            ]], 200),
        ]);

        $this->artisan('pod:check-behavior-alerts')->assertExitCode(0);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'type' => 'pod_behavior_fatigue',
        ]);
    }

    public function test_does_not_duplicate_notification_within_remind_window(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake([
            '*/tms/fleet-positions' => Http::response(['data' => [
                [
                    'id_dsd' => 1, 'nomor_do' => 'DO/1',
                    'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111'],
                    'status' => 'mulai', 'is_insufficient_rest' => true, 'harsh_driving_events' => [], 'is_excessive_driving_today' => false,
                ],
            ]], 200),
        ]);

        $this->artisan('pod:check-behavior-alerts')->assertExitCode(0);
        $this->artisan('pod:check-behavior-alerts')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_does_not_notify_when_no_issues_present(): void
    {
        $jakarta = Branch::create(['code' => 'JKT', 'name' => 'Jakarta']);
        Driver::create(['syop_driver_id' => 691, 'name' => 'BAMBANG', 'branch_id' => $jakarta->id, 'status' => 'aktif']);
        $this->timLogistikUser($jakarta);

        $this->configureOspod();
        Http::fake([
            '*/tms/fleet-positions' => Http::response(['data' => [
                [
                    'id_dsd' => 1, 'nomor_do' => 'DO/1',
                    'driver' => ['syop_driver_id' => 691, 'nama' => 'BAMBANG', 'no_telepon' => '081111111111'],
                    'status' => 'mulai', 'is_insufficient_rest' => false, 'harsh_driving_events' => [], 'is_excessive_driving_today' => false,
                ],
            ]], 200),
        ]);

        $this->artisan('pod:check-behavior-alerts')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_skips_gracefully_when_ospod_unreachable(): void
    {
        $this->configureOspod();
        Http::fake(['*/tms/fleet-positions' => Http::response(null, 500)]);

        $this->artisan('pod:check-behavior-alerts')->assertExitCode(0);

        $this->assertDatabaseCount('notifications', 0);
    }
}
